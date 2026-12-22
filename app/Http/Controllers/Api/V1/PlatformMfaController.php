<?php
namespace App\Http\Controllers\Api\V1;

use App\Services\PlatformMfa as Mfa;
use App\Services\BillingAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class PlatformMfaController
{
    private function reply(array $data){return response()->json($data)->header('Cache-Control','no-store, private');}
    public function status(Request $r){
        $id=$r->user('api')->id;
        $row=DB::table('platform_mfa_credentials')->where('user_id',$id)->first();
        return $this->reply(['enrolled'=>$row?->confirmed_at!==null,'required'=>Mfa::required($id),'authorized'=>Mfa::authorized($r)]);
    }
    public function enroll(Request $r){
        $v=$r->validate(['password'=>'required|string|max:1024']);$u=$r->user('api');Mfa::throttle($u->id);
        abort_unless(Hash::check($v['password'],$u->password),403,'Senha inválida.');
        $secret=random_bytes(20);
        DB::transaction(function()use($r,$u,$secret){
            DB::table('users')->where('id',$u->id)->lockForUpdate()->firstOrFail();
            $row=DB::table('platform_mfa_credentials')->where('user_id',$u->id)->lockForUpdate()->first();
            abort_if($row?->confirmed_at!==null,409,'Segundo fator já cadastrado.');
            DB::table('platform_mfa_credentials')->updateOrInsert(['user_id'=>$u->id],['secret_ciphertext'=>Crypt::encryptString(base64_encode($secret)),'enrollment_jwt_hash'=>Mfa::jwtHash($r),'enrollment_expires_at'=>now()->addMinutes(10),'created_at'=>now(),'updated_at'=>now()]);
        });
        return $this->reply(['secret'=>Mfa::encode($secret),'algorithm'=>'SHA1','digits'=>6,'period'=>30,'expires_in'=>600]);
    }
    public function confirm(Request $r){
        $v=$r->validate(['code'=>'required|string|size:6']);$id=$r->user('api')->id;Mfa::throttle($id);
        $data=DB::transaction(function()use($r,$v,$id){
            $row=DB::table('platform_mfa_credentials')->where('user_id',$id)->lockForUpdate()->firstOrFail();
            abort_unless($row->confirmed_at===null&&$row->enrollment_expires_at>now()->toDateTimeString()&&hash_equals((string)$row->enrollment_jwt_hash,Mfa::jwtHash($r)),409,'Cadastro expirado. Inicie novamente.');
            $counter=Mfa::matchingCounter(Mfa::decrypt($row),$v['code'],null);abort_if($counter===null,422,'Código inválido.');
            $codes=[];$hashes=[];for($i=0;$i<8;$i++){$code=bin2hex(random_bytes(16));$codes[]=$code;$hashes[]=hash('sha256',$code);}
            DB::table('platform_mfa_credentials')->where('user_id',$id)->update(['confirmed_at'=>now(),'last_counter'=>$counter,'recovery_hashes'=>json_encode($hashes,JSON_THROW_ON_ERROR),'enrollment_jwt_hash'=>null,'enrollment_expires_at'=>null,'updated_at'=>now()]);
            BillingAudit::record($r,'mfa_enrolled','operator',(string)$id,null,['enrolled'=>true],'Segundo fator confirmado');
            return [...Mfa::grant($r),'recovery_codes'=>$codes];
        },3);
        Mfa::clearThrottle($id);return $this->reply($data);
    }
    public function unlock(Request $r){
        $v=$r->validate(['code'=>'required|string|max:32']);$id=$r->user('api')->id;Mfa::throttle($id);
        $data=DB::transaction(function()use($r,$v,$id){
            $row=DB::table('platform_mfa_credentials')->where('user_id',$id)->whereNotNull('confirmed_at')->lockForUpdate()->firstOrFail();
            $code=trim($v['code']);$counter=Mfa::matchingCounter(Mfa::decrypt($row),$code,$row->last_counter===null?null:(int)$row->last_counter);
            $recovery=false;
            if($counter===null){
                $hashes=json_decode($row->recovery_hashes??'[]',true,512,JSON_THROW_ON_ERROR);$hash=hash('sha256',strtolower($code));$index=array_search($hash,$hashes,true);
                abort_if($index===false,422,'Código inválido ou já utilizado.');
                unset($hashes[$index]);$recovery=true;
                DB::table('platform_mfa_credentials')->where('user_id',$id)->update(['recovery_hashes'=>json_encode(array_values($hashes),JSON_THROW_ON_ERROR),'updated_at'=>now()]);
            }else DB::table('platform_mfa_credentials')->where('user_id',$id)->update(['last_counter'=>$counter,'updated_at'=>now()]);
            BillingAudit::record($r,'mfa_unlocked','operator',(string)$id,null,['recovery_used'=>$recovery],'Segundo fator validado');
            return Mfa::grant($r);
        },3);
        Mfa::clearThrottle($id);return $this->reply($data);
    }
    public function lock(Request $r){
        DB::transaction(function () use ($r): void {
            $id=$r->user('api')->id;$jwt=Mfa::jwtHash($r);
            DB::table('platform_mfa_credentials')->where('user_id',$id)->lockForUpdate()->first();
            DB::table('platform_mfa_grants')->where('user_id',$id)->where('jwt_hash',$jwt)->delete();
            DB::table('platform_vehicle_access')->where('actor_id',$id)->where('jwt_hash',$jwt)->where('expires_at','>',now())->update(['expires_at'=>now()]);
            BillingAudit::record($r,'mfa_locked','operator',(string)$id,null,['locked'=>true],'Sessão administrativa bloqueada');
        },3);
        return response()->noContent();
    }
}
