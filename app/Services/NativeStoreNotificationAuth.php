<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;

class NativeStoreNotificationAuth
{
    public static function enabled(): bool {
        return NativeStoreBilling::enabled() && (bool)config('services.native_store.notifications_enabled');
    }

    private static function decode(string $value): string {
        abort_unless(preg_match('/^[A-Za-z0-9_-]+$/D',$value),401);
        $decoded=base64_decode(strtr($value,'-_','+/'),true);
        abort_unless($decoded!==false,401);
        return $decoded;
    }

    public function google(string $token): void {
        $aud=(string)config('services.native_store.google_push_audience');
        $email=(string)config('services.native_store.google_push_email');
        $subject=(string)config('services.native_store.google_push_subject');
        abort_unless($aud!==''&&$email!==''&&$subject!=='',503);
        abort_unless(strlen($token)<=8192,401);
        $parts=explode('.',$token);
        abort_unless(count($parts)===3,401);
        [$header,$payload,$signature]=$parts;
        $h=json_decode(self::decode($header),true,8);
        $c=json_decode(self::decode($payload),true,8);
        abort_unless(is_array($h)&&is_array($c)&&($h['alg']??null)==='RS256'&&is_string($h['kid']??null)&&preg_match('/^[a-zA-Z0-9_-]{1,128}$/D',$h['kid']),401);
        $certs=Cache::remember('native-store:google-push-certs',now()->addMinutes(5),function(){
            try{$r=Http::acceptJson()->connectTimeout(3)->timeout(8)->withoutRedirecting()->get('https://www.googleapis.com/oauth2/v1/certs');}
            catch(\Throwable){abort(503,'Chaves Google indisponíveis.');}
            abort_unless($r->successful()&&is_array($r->json()),503);
            return $r->json();
        });
        $pem=$certs[$h['kid']]??null;
        abort_unless(is_string($pem)&&openssl_verify($header.'.'.$payload,self::decode($signature),$pem,OPENSSL_ALGO_SHA256)===1,401);
        $now=time();
        abort_unless(in_array($c['iss']??null,['accounts.google.com','https://accounts.google.com'],true)
            &&($c['aud']??null)===$aud&&($c['email']??null)===$email&&($c['sub']??null)===$subject
            &&($c['email_verified']??null)===true&&is_int($c['iat']??null)&&is_int($c['exp']??null)
            &&$c['iat']<=$now+60&&$c['exp']>$now&&$c['exp']-$c['iat']<=3600&&$c['exp']>$c['iat'],401);
    }

    public function apple(string $signed,NativeStoreVerifier $verifier): array {
        return $verifier->decodeNotification($signed);
    }
}
