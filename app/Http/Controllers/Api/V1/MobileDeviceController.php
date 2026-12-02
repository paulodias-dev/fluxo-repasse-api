<?php
namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AccountPrivacy;
use App\Services\FcmPushDelivery;
use App\Services\CollaborationAccess;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class MobileDeviceController extends Controller
{
    public function index(Request $request, CollaborationAccess $access): JsonResponse
    {
        $actor = $access->actor($request);
        return $this->reply(['delivery_enabled'=>FcmPushDelivery::configured(),
            'device_count'=>DB::table('fcm_devices')->where('user_id',$actor->id)
                ->where('tenant_id',TenantContext::requireId())->where('auth_version',$actor->auth_version)
                ->where('expires_at','>',now())->count()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id'=>['required','uuid'], 'platform'=>['required','in:ios,android'],
            'push_token'=>['required','string','min:20','max:4096','regex:/^[A-Za-z0-9:_\-]+$/D'],
            'consent'=>['required','accepted'], 'user_id'=>['prohibited'],'tenant_id'=>['prohibited'],
        ]);
        DB::transaction(function () use ($request,$data): void {
            $actor = AccountPrivacy::lockCurrentIdentity($request);
            $hash = hash('sha256',$data['push_token']);
            $device = strtolower($data['device_id']);
            $existing = DB::table('fcm_devices')->where('device_id',$device)->lockForUpdate()->first();
            abort_if($existing && (int)$existing->user_id !== (int)$actor->id && !hash_equals($existing->token_hash,$hash),409,'Instalação incompatível.');
            $byToken = DB::table('fcm_devices')->where('token_hash',$hash)->lockForUpdate()->first();
            if ($byToken && $byToken->device_id !== $device) abort(409,'Instalação incompatível.');
            $same = $existing && (int)$existing->user_id === (int)$actor->id && (int)$existing->auth_version === (int)$actor->auth_version && hash_equals($existing->token_hash,$hash);
            $cursor = $same ? (int)$existing->notification_cursor : (int)DB::table('collab_notifications')->where('recipient_id',$actor->id)->max('id');
            DB::table('fcm_devices')->updateOrInsert(['device_id'=>$device],[
                'token_hash'=>$hash,'token_ciphertext'=>Crypt::encryptString($data['push_token']),
                'user_id'=>$actor->id,'tenant_id'=>TenantContext::requireId(),'auth_version'=>$actor->auth_version,
                'platform'=>$data['platform'],'notification_cursor'=>$cursor,'expires_at'=>now()->addDays(30),
                'created_at'=>$existing?->created_at ?? now(),'updated_at'=>now(),
            ]);
        },3);
        return $this->reply(['data'=>['enabled'=>true,'delivery_enabled'=>FcmPushDelivery::configured(),'expires_in_days'=>30]]);
    }

    public function destroy(Request $request,string $device): JsonResponse
    {
        DB::transaction(function () use ($request,$device): void {
            $actor=AccountPrivacy::lockCurrentIdentity($request);
            DB::table('fcm_devices')->where('user_id',$actor->id)->where('tenant_id',TenantContext::requireId())->where('device_id',strtolower($device))->delete();
        },3);
        return $this->reply(['data'=>['enabled'=>false]]);
    }
    public function destroyAll(Request $request): JsonResponse
    {
        DB::transaction(function () use ($request): void {
            $actor=AccountPrivacy::lockCurrentIdentity($request);
            DB::table('fcm_devices')->where('user_id',$actor->id)->delete();
        },3);
        return $this->reply(['data'=>['enabled'=>false]]);
    }
    private function reply(array $body): JsonResponse
    {
        return response()->json($body)->header('Cache-Control','no-store, private');
    }
}
