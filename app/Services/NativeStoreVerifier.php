<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;

class NativeStoreVerifier
{
    public static function configured(string $channel): bool
    {
        $c=config('services.native_store');
        if($channel==='google_play')return preg_match('/^[a-zA-Z0-9_.]+$/D',(string)$c['google_package']) && is_file($c['google_credentials_path']) && is_readable($c['google_credentials_path']);
        return $channel==='apple' && !empty($c['apple_bundle']) && !empty($c['apple_issuer']) && !empty($c['apple_key_id'])
            && is_file($c['apple_key_path']) && is_readable($c['apple_key_path']) && is_file($c['apple_root_path']) && is_readable($c['apple_root_path']);
    }

    private static function b64(string $s):string {return rtrim(strtr(base64_encode($s),'+/','-_'),'=');}
    private static function decode(string $s):string
    {
        $d=base64_decode(strtr($s,'-_','+/'),true);
        if($d===false)throw new \RuntimeException('Resposta inválida da loja.');
        return $d;
    }
    private static function derInt(string $s):string {
        $s=ltrim($s,"\0"); if($s==='')$s="\0";
        if(ord($s[0])>=128)$s="\0".$s;
        return "\x02".chr(strlen($s)).$s;
    }
    private static function rawToDer(string $s):string {
        abort_unless(strlen($s)===64,502,'Assinatura Apple inválida.');
        $v=self::derInt(substr($s,0,32)).self::derInt(substr($s,32));return "\x30".chr(strlen($v)).$v;
    }
    private static function derToRaw(string $s):string {
        // ECDSA P-256 DER lengths are always short form.
        if(strlen($s)<8||ord($s[0])!==48||ord($s[1])!==strlen($s)-2||ord($s[2])!==2)throw new \RuntimeException('Chave Apple inválida.');
        $l=ord($s[3]);$r=substr($s,4,$l);$i=4+$l;
        if($i+2>strlen($s)||ord($s[$i])!==2||$i+2+ord($s[$i+1])!==strlen($s))throw new \RuntimeException('Chave Apple inválida.');
        $v=substr($s,$i+2);$r=ltrim($r,"\0");$v=ltrim($v,"\0");
        if(strlen($r)>32||strlen($v)>32)throw new \RuntimeException('Chave Apple inválida.');
        return str_pad($r,32,"\0",STR_PAD_LEFT).str_pad($v,32,"\0",STR_PAD_LEFT);
    }
    private function signed(array $header,array $claims,string $key,bool $ec=false):string {
        $jwt=self::b64(json_encode($header,JSON_THROW_ON_ERROR)).'.'.self::b64(json_encode($claims,JSON_THROW_ON_ERROR));
        if(!openssl_sign($jwt,$sig,$key,OPENSSL_ALGO_SHA256))throw new \RuntimeException('Credencial da loja inválida.');
        return $jwt.'.'.self::b64($ec?self::derToRaw($sig):$sig);
    }
    private function client() {return Http::acceptJson()->connectTimeout(3)->timeout(12)->withoutRedirecting();}
    private function googleAccess():string {
        $c=json_decode(file_get_contents(config('services.native_store.google_credentials_path')),true,16,JSON_THROW_ON_ERROR);
        if(($c['type']??null)!=='service_account'||!is_string($c['client_email']??null)||!is_string($c['private_key']??null))throw new \RuntimeException('Credencial Google inválida.');
        return Cache::remember('store:google:'.hash('sha256',$c['client_email'].':'.($c['private_key_id']??'')),now()->addMinutes(40),function()use($c){
            $jwt=$this->signed(['alg'=>'RS256','typ'=>'JWT'],['iss'=>$c['client_email'],'scope'=>'https://www.googleapis.com/auth/androidpublisher','aud'=>'https://oauth2.googleapis.com/token','iat'=>time(),'exp'=>time()+3600],$c['private_key']);
            $response=$this->client()->asForm()->post('https://oauth2.googleapis.com/token',['grant_type'=>'urn:ietf:params:oauth:grant-type:jwt-bearer','assertion'=>$jwt]);
            $token=$response->json('access_token');abort_unless($response->successful()&&is_string($token)&&$token!=='',503,'Google Play indisponível.');
            return $token;
        });
    }
    private function google(string $reference):array {
        $access=$this->googleAccess();$base='https://androidpublisher.googleapis.com/androidpublisher/v3/applications/'.rawurlencode(config('services.native_store.google_package'));
        $response=$this->client()->withToken($access)->get($base.'/purchases/subscriptionsv2/tokens/'.rawurlencode($reference));
        abort_unless($response->successful()&&is_array($response->json()),502,'Google Play não confirmou a compra.');
        $d=$response->json();abort_unless(array_key_exists('testPurchase',$d),422,'Somente compras de teste são aceitas.');
        abort_unless(is_array($d['lineItems']??null)&&count($d['lineItems'])===1,422,'Compra com múltiplos itens não suportada.');
        $item=$d['lineItems'][0];$state=$d['subscriptionState']??'';
        $account=$d['externalAccountIdentifiers']['obfuscatedExternalAccountId']??null;
        $product=$item['productId']??null;$basePlan=$item['offerDetails']['basePlanId']??null;
        abort_unless(is_string($account)&&is_string($product)&&is_string($basePlan)&&!empty($item['expiryTime']),422,'Compra sem vínculo ou produto verificável.');
        $until=CarbonImmutable::parse($item['expiryTime'])->utc();
        $replaced=isset($d['canceledStateContext']['replacementCancellation']);
        $active=!$replaced&&in_array($state,['SUBSCRIPTION_STATE_ACTIVE','SUBSCRIPTION_STATE_CANCELED','SUBSCRIPTION_STATE_IN_GRACE_PERIOD'],true)&&$until->isFuture();
        return ['account'=>$account,'product'=>$product,'base_plan'=>$basePlan,'reference'=>$reference,'key'=>hash('sha256','google:'.$reference),'paid_until'=>$active?$until:null,
            'status'=>$active?($state==='SUBSCRIPTION_STATE_CANCELED'?'cancelled':'active'):($state==='SUBSCRIPTION_STATE_PENDING'?'pending':(in_array($state,['SUBSCRIPTION_STATE_ON_HOLD','SUBSCRIPTION_STATE_PAUSED'],true)?'paused':'expired')),
            'acknowledged'=>($d['acknowledgementState']??null)==='ACKNOWLEDGEMENT_STATE_ACKNOWLEDGED','linked_reference'=>$d['linkedPurchaseToken']??null];
    }

    public function acknowledgeGoogle(string $reference,string $product):void {
        $base='https://androidpublisher.googleapis.com/androidpublisher/v3/applications/'.rawurlencode(config('services.native_store.google_package'));
        $response=$this->client()->withToken($this->googleAccess())->post($base.'/purchases/subscriptions/'.rawurlencode($product).'/tokens/'.rawurlencode($reference).':acknowledge',[]);
        abort_unless($response->successful(),502,'Google Play não confirmou a finalização.');
    }

    /** Only JWS returned by authenticated Apple Server API; never accept client-supplied claims. */
    private function appleClaims(string $jwt):array {
        abort_unless(strlen($jwt)<50000,502);
        $parts=explode('.',$jwt);abort_unless(count($parts)===3,502);
        [$h,$p,$sig]=$parts;$header=json_decode(self::decode($h),true,16,JSON_THROW_ON_ERROR);
        abort_unless(($header['alg']??null)==='ES256'&&is_array($header['x5c']??null)&&count($header['x5c'])===3,502,'Cadeia Apple inválida.');
        $certs=[];
        foreach($header['x5c'] as $cert){
            abort_unless(is_string($cert)&&base64_decode($cert,true)!==false,502);
            $certs[]="-----BEGIN CERTIFICATE-----\n".chunk_split($cert,64,"\n")."-----END CERTIFICATE-----\n";
        }
        $root=file_get_contents(config('services.native_store.apple_root_path'));
        $fingerprint=openssl_x509_fingerprint($certs[2],'sha256');
        abort_unless(is_string($fingerprint)&&$fingerprint===openssl_x509_fingerprint($root,'sha256'),502,'Raiz Apple inválida.');
        $leaf=openssl_x509_parse($certs[0]);$intermediate=openssl_x509_parse($certs[1]);
        abort_unless(isset($leaf['extensions']['1.2.840.113635.100.6.11.1'],$intermediate['extensions']['1.2.840.113635.100.6.2.1'])&&str_contains($intermediate['extensions']['basicConstraints']??'','CA:TRUE'),502,'Certificado Apple sem finalidade de assinatura.');
        foreach($certs as $cert){$info=openssl_x509_parse($cert);abort_unless($info&&$info['validFrom_time_t']<=time()&&$info['validTo_time_t']>=time(),502,'Certificado Apple vencido.');}
        abort_unless(openssl_x509_verify($certs[0],openssl_pkey_get_public($certs[1]))===1&&openssl_x509_verify($certs[1],openssl_pkey_get_public($root))===1,502,'Cadeia Apple inválida.');
        abort_unless(openssl_verify($h.'.'.$p,self::rawToDer(self::decode($sig)),openssl_pkey_get_public($certs[0]),OPENSSL_ALGO_SHA256)===1,502,'Assinatura Apple inválida.');
        $data=json_decode(self::decode($p),true,16,JSON_THROW_ON_ERROR);abort_unless(is_array($data),502);return $data;
    }
    public function decodeNotification(string $signed): array {
        $data=$this->appleClaims($signed);
        $id=$data['notificationUUID']??null;
        abort_unless(is_string($id)&&preg_match('/^[a-fA-F0-9-]{36}$/D',$id)&&($data['version']??null)==='2.0',422);
        $body=$data['data']??null;
        // TEST or non-transaction messages never confer rights.
        if(($data['notificationType']??null)==='TEST')return ['id'=>strtolower($id),'reference'=>null];
        abort_unless(is_array($body)&&($body['bundleId']??null)===config('services.native_store.apple_bundle')&&($body['environment']??null)==='Sandbox',422);
        if(!isset($body['signedTransactionInfo']))return ['id'=>strtolower($id),'reference'=>null];
        $tx=$this->appleClaims($body['signedTransactionInfo']);
        abort_unless(($tx['bundleId']??null)===config('services.native_store.apple_bundle')&&($tx['environment']??null)==='Sandbox',422);
        if(($tx['type']??null)!=='Auto-Renewable Subscription')return ['id'=>strtolower($id),'reference'=>null];
        $reference=$tx['originalTransactionId']??null;
        abort_unless(is_string($reference)&&preg_match('/^[0-9]{1,32}$/D',$reference),422);
        return ['id'=>strtolower($id),'reference'=>$reference];
    }
    private function apple(string $reference,bool $resolved=false):array {
        $c=config('services.native_store');$now=time();
        $token=$this->signed(['alg'=>'ES256','kid'=>$c['apple_key_id'],'typ'=>'JWT'],['iss'=>$c['apple_issuer'],'iat'=>$now,'exp'=>$now+600,'aud'=>'appstoreconnect-v1','bid'=>$c['apple_bundle']],file_get_contents($c['apple_key_path']),true);
        $response=$this->client()->withToken($token)->get('https://api.storekit-sandbox.apple.com/inApps/v1/subscriptions/'.rawurlencode($reference));
        abort_unless($response->successful(),502,'Apple não confirmou a compra.');
        $d=$response->json();abort_unless(($d['environment']??null)==='Sandbox'&&($d['bundleId']??null)===$c['apple_bundle'],422,'Ambiente ou aplicativo inválido.');
        $matches=[];
        foreach($d['data']??[] as $group)foreach($group['lastTransactions']??[] as $last){
            $tx=$this->appleClaims($last['signedTransactionInfo']??'');
            if(($tx['originalTransactionId']??null)===$reference||($tx['transactionId']??null)===$reference)$matches[]=[$tx,$last];
        }
        // A current transaction ID can be older after renewal. Resolve its original ID via transaction endpoint.
        if(count($matches)===0){
            abort_if($resolved,422,'Assinatura original Apple não encontrada.');
            $res=$this->client()->withToken($token)->get('https://api.storekit-sandbox.apple.com/inApps/v1/transactions/'.rawurlencode($reference));
            abort_unless($res->successful(),502,'Transação Apple não encontrada.');
            $tx=$this->appleClaims($res->json('signedTransactionInfo')??'');
            abort_unless(($tx['transactionId']??null)===$reference&&($tx['bundleId']??null)===$c['apple_bundle']&&($tx['environment']??null)==='Sandbox',422);
            $original=$tx['originalTransactionId']??null;
            abort_unless(is_string($original)&&$original!==$reference&&preg_match('/^[0-9]{1,32}$/D',$original),422);
            return $this->apple($original,true);
        }
        abort_unless(count($matches)===1,422,'Assinatura Apple ambígua.');
        [$tx,$last]=$matches[0];
        abort_unless(($tx['bundleId']??null)===$c['apple_bundle']&&($tx['environment']??null)==='Sandbox'&&($tx['type']??null)==='Auto-Renewable Subscription'
            &&($tx['inAppOwnershipType']??null)==='PURCHASED'&&is_string($tx['appAccountToken']??null)&&is_string($tx['productId']??null)&&is_int($tx['expiresDate']??null),422,'Compra Apple sem vínculo verificável.');
        $expiry=CarbonImmutable::createFromTimestampMs($tx['expiresDate'],'UTC');
        $status=(int)($last['status']??0);
        $renewal=$this->appleClaims($last['signedRenewalInfo']??'');
        abort_unless(($renewal['originalTransactionId']??null)===$tx['originalTransactionId'],422);
        // Grace period uses provider-signed grace expiry, not an invented extension.
        if($status===4&&is_int($renewal['gracePeriodExpiresDate']??null))$expiry=CarbonImmutable::createFromTimestampMs($renewal['gracePeriodExpiresDate'],'UTC');
        $active=in_array($status,[1,4],true)&&!isset($tx['revocationDate'])&&$expiry->isFuture();
        return ['account'=>strtolower($tx['appAccountToken']),'product'=>$tx['productId'],'base_plan'=>null,'reference'=>$tx['originalTransactionId'],'key'=>hash('sha256','apple:'.$tx['originalTransactionId']),
            'paid_until'=>$active?$expiry:null,'status'=>$active?((int)($renewal['autoRenewStatus']??0)===0?'cancelled':'active'):($status===3?'paused':'expired'),'acknowledged'=>true,'linked_reference'=>null];
    }

    public function verify(string $channel,string $reference):array {
        abort_unless(self::configured($channel),503,'Canal de teste não configurado.');
        try{return $channel==='google_play'?$this->google($reference):$this->apple($reference);}
        catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){throw $e;}
        catch(\Throwable){abort(502,'Não foi possível validar a compra na loja.');}
    }
}
