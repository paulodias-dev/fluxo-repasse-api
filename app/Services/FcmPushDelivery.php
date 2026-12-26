<?php
namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class FcmPushDelivery
{
    private static function credentialsPath(): string
    {
        $configured=trim((string)config('services.fcm.credentials_path'));
        if ($configured==='') return '';

        $absolute=str_starts_with($configured,'/') || preg_match('/^[A-Za-z]:[\\\\\\/]/D',$configured)===1;
        $path=$absolute ? $configured : base_path(ltrim($configured,'/\\\\'));

        // Accept both the full file path and the firebase credentials directory.
        if (is_dir($path)) $path=rtrim($path,'/\\\\').DIRECTORY_SEPARATOR.'firebase-credentials.json';
        return $path;
    }

    public static function configured(): bool
    {
        return (bool)config('services.fcm.enabled') && preg_match('/^[a-z][a-z0-9-]{4,62}$/D',(string)config('services.fcm.project_id')) === 1
            && is_file(self::credentialsPath()) && is_readable(self::credentialsPath());
    }
    private static function b64(string $value): string { return rtrim(strtr(base64_encode($value),'+/','-_'),'='); }
    private function accessToken(): string
    {
        $path=self::credentialsPath();
        $credentials=json_decode(file_get_contents($path),true,16,JSON_THROW_ON_ERROR);
        if (($credentials['type']??null)!=='service_account' || ($credentials['project_id']??null)!==config('services.fcm.project_id')
            || !is_string($credentials['client_email']??null) || !is_string($credentials['private_key']??null)) throw new \RuntimeException('FCM indisponível.');
        $key='fcm:oauth:'.hash('sha256',$credentials['client_email'].':'.($credentials['private_key_id']??''));
        return Cache::remember($key,now()->addMinutes(45),function() use($credentials): string {
            $now=time();
            $jwt=self::b64(json_encode(['alg'=>'RS256','typ'=>'JWT'],JSON_THROW_ON_ERROR)).'.'.self::b64(json_encode([
                'iss'=>$credentials['client_email'],'scope'=>'https://www.googleapis.com/auth/firebase.messaging',
                'aud'=>'https://oauth2.googleapis.com/token','iat'=>$now,'exp'=>$now+3600,
            ],JSON_THROW_ON_ERROR));
            if (!openssl_sign($jwt,$signature,$credentials['private_key'],OPENSSL_ALGO_SHA256)) throw new \RuntimeException('FCM indisponível.');
            $response=Http::asForm()->connectTimeout(3)->timeout(8)->withOptions(['allow_redirects'=>false])->post('https://oauth2.googleapis.com/token',[
                'grant_type'=>'urn:ietf:params:oauth:grant-type:jwt-bearer','assertion'=>$jwt.'.'.self::b64($signature),
            ]);
            $token=$response->json('access_token');
            if (!$response->successful()||!is_string($token)||$token==='') throw new \RuntimeException('FCM indisponível.');
            return $token;
        });
    }
    private function eligible(object $row): bool
    {
        $user=\App\Models\User::withoutGlobalScope('tenant')->find($row->user_id);
        return $user && (int)$user->tenant_id===(int)$row->tenant_id && (int)$user->auth_version===(int)$row->auth_version
            && WorkspacePilot::allowsSession($user,(int)$row->tenant_id,null);
    }
    public function run(): array
    {
        $result=['attempted'=>0,'accepted'=>0,'failed'=>0];
        if (!self::configured()) return $result;
        DB::table('fcm_devices')->whereNull('revoked_at')->where('expires_at','<=',now())->update(['revoked_at'=>now(),'token_ciphertext'=>null,'updated_at'=>now()]);
        try { $access=$this->accessToken(); } catch (\Throwable) { $result['failed']=1; return $result; }
        DB::table('fcm_devices')->whereNull('revoked_at')->select('id')->chunkById(100,function($devices) use(&$result,$access): void {
            foreach($devices as $device) {
                $claim=DB::transaction(function() use($device): ?object {
                    $row=DB::table('fcm_devices')->where('id',$device->id)->whereNull('revoked_at')->where('expires_at','>',now())->lockForUpdate()->first();
                    if (!$row || !$this->eligible($row)) return null;
                    $latest=(int)DB::table('collab_notifications')->where('recipient_id',$row->user_id)
                        ->where('id','>',$row->notification_cursor)->whereNull('read_at')->max('id');
                    if (!$latest) return null;
                    DB::table('fcm_devices')->where('id',$row->id)->update(['notification_cursor'=>$latest,'updated_at'=>now()]);
                    return $row;
                },3);
                if (!$claim) continue;
                // Revalidate immediately before I/O. Delivery already in flight cannot be recalled.
                $current=DB::table('fcm_devices')->where('id',$claim->id)->where('token_hash',$claim->token_hash)->where('user_id',$claim->user_id)->where('auth_version',$claim->auth_version)->whereNull('revoked_at')->where('expires_at','>',now())->first();
                if (!$current || !$this->eligible($current)) continue;
                $result['attempted']++;
                try {
                    $response=Http::withToken($access)->acceptJson()->asJson()->connectTimeout(3)->timeout(8)->withOptions(['allow_redirects'=>false])
                        ->post('https://fcm.googleapis.com/v1/projects/'.config('services.fcm.project_id').'/messages:send',['message'=>[
                            'token'=>Crypt::decryptString($current->token_ciphertext),
                            'notification'=>['title'=>'Fluxo Repasse','body'=>'Você tem uma nova atualização. Abra o aplicativo para consultar.'],
                            'data'=>['screen'=>'connections'],'android'=>['ttl'=>'300s'],
                            'apns'=>['headers'=>['apns-expiration'=>(string)(time()+300)]],
                        ]]);
                    if ($response->successful() && is_string($response->json('name'))) $result['accepted']++;
                    else {
                        $result['failed']++;
                        foreach ((array)$response->json('error.details') as $detail) {
                            if (($detail['errorCode']??null)==='UNREGISTERED') DB::table('fcm_devices')->where('id',$current->id)->where('token_ciphertext',$current->token_ciphertext)->update(['revoked_at'=>now(),'token_ciphertext'=>null,'updated_at'=>now()]);
                        }
                    }
                } catch (\Throwable) { $result['failed']++; }
            }
        });
        return $result;
    }
}
