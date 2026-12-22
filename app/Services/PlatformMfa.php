<?php
namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

final class PlatformMfa
{
    private const ALPHABET='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    public static function encode(string $bytes):string {
        $bits='';foreach(str_split($bytes) as $byte)$bits.=str_pad(decbin(ord($byte)),8,'0',STR_PAD_LEFT);
        $out='';foreach(str_split($bits,5) as $chunk)$out.=self::ALPHABET[bindec(str_pad($chunk,5,'0'))];return $out;
    }
    // RFC 6238: SHA-1, 30-second steps, 6 digits. Secret is binary internally.
    public static function code(string $secret,int $counter):string {
        $h=hash_hmac('sha1',pack('N2',intdiv($counter,4294967296),$counter%4294967296),$secret,true);
        $offset=ord($h[strlen($h)-1])&15;
        $number=unpack('N',substr($h,$offset,4))[1]&0x7fffffff;
        return str_pad((string)($number%1000000),6,'0',STR_PAD_LEFT);
    }
    public static function matchingCounter(string $secret,string $code,?int $last,?int $time=null):?int {
        if(!preg_match('/^[0-9]{6}$/D',$code))return null;
        $now=intdiv($time??time(),30);
        foreach([$now,$now-1,$now+1] as $counter)if($counter>=0&&($last===null||$counter>$last)&&hash_equals(self::code($secret,$counter),$code))return $counter;
        return null;
    }
    public static function required(int $user):bool {
        return PlatformScopes::restricted($user)||(bool)config('auth.platform_mfa_required')||DB::table('platform_mfa_credentials')->where('user_id',$user)->whereNotNull('confirmed_at')->exists();
    }
    public static function jwtHash(Request $r):string {return hash('sha256',(string)$r->bearerToken());}
    public static function authorized(Request $r):bool {
        $token=$r->header('X-Platform-MFA');
        if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token))return false;
        return DB::table('platform_mfa_grants')->where('token_hash',hash('sha256',$token))->where('user_id',$r->user('api')->id)->where('jwt_hash',self::jwtHash($r))->where('expires_at','>',now())->exists();
    }
    public static function throttle(int $id):void {
        $key='platform-mfa:'.$id;
        abort_if(RateLimiter::tooManyAttempts($key,5),429,'Muitas tentativas. Tente novamente em um minuto.');
        RateLimiter::hit($key,60);
    }
    public static function clearThrottle(int $id):void {RateLimiter::clear('platform-mfa:'.$id);}
    public static function grant(Request $r):array {
        $id=$r->user('api')->id;$jwt=self::jwtHash($r);$token=bin2hex(random_bytes(32));$until=now()->addMinutes(30);
        DB::table('platform_vehicle_access')->where('actor_id',$id)->where('jwt_hash',$jwt)->where('expires_at','>',now())->update(['expires_at'=>now()]);
        DB::table('platform_mfa_grants')->where('user_id',$id)->where(function($q)use($jwt){$q->where('jwt_hash',$jwt)->orWhere('expires_at','<=',now());})->delete();
        DB::table('platform_mfa_grants')->insert(['token_hash'=>hash('sha256',$token),'user_id'=>$id,'jwt_hash'=>$jwt,'expires_at'=>$until,'created_at'=>now()]);
        return ['mfa_token'=>$token,'expires_at'=>$until->toIso8601String()];
    }
    public static function decrypt(object $row):string {return base64_decode(Crypt::decryptString($row->secret_ciphertext),true);}
}

