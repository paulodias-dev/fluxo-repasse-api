<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class NativeStoreBilling
{
    public function __construct(private readonly NativeStoreVerifier $verifier) {}
    public static function enabled():bool {
        return app()->environment(['local','testing'])&&(bool)config('services.native_store.sandbox_enabled');
    }
    public static function visibleEnvironments():array {
        return app()->environment(['local','testing'])?(self::enabled()?['production','test','native_test']:['production','test']):['production'];
    }
    public static function reservationActive(int $tenant):bool {
        return self::enabled()&&DB::table('tenants')->where('id',$tenant)->where('store_checkout_until','>',now())->exists();
    }
    public static function unresolvedIntent(int $tenant):bool {
        return self::enabled()&&DB::table('tenants')->where('id',$tenant)->whereNotNull('store_checkout_snapshot')->exists();
    }
    public static function hasOpen(int $tenant):bool {
        return self::enabled()&&DB::table('saas_subscriptions')->where('tenant_id',$tenant)->where('environment','native_test')->where(fn($q)=>$q->where('paid_until','>',now())->orWhereIn('status',['pending','active','paused','conflict']))->exists();
    }
    public static function validateMapping(array $v,?int $id):void {
        foreach(['apple','google'] as $prefix){
            $m=$v[$prefix.'_monthly_sku']??null;$a=$v[$prefix.'_annual_sku']??null;
            if($m&&$a&&$m===$a)throw ValidationException::withMessages([$prefix.'_annual_sku'=>'Use um produto distinto por periodicidade.']);
            foreach([$m,$a] as $sku)if($sku&&DB::table('saas_plans')->when($id,fn($q)=>$q->where('id','!=',$id))->where(fn($q)=>$q->where($prefix.'_monthly_sku',$sku)->orWhere($prefix.'_annual_sku',$sku))->exists())throw ValidationException::withMessages([$prefix.'_monthly_sku'=>'Produto já associado a outro plano.']);
            foreach(['monthly','annual'] as $period){
                $sku=$v[$prefix.'_'.$period.'_sku']??null;
                if(!$sku)continue;
                $base=$prefix==='google'?($v['google_'.$period.'_base_plan']??null):null;
                $channel=$prefix==='google'?'google_play':'apple';
                $historical=DB::table('saas_subscriptions')->where('channel',$channel)->where('store_product_id',$sku)
                    ->where(fn($q)=>$q->where('plan_id','!=',$id??0)->orWhere('billing_period','!=',$period)
                        ->orWhere(fn($r)=>$base===null?$r->whereNotNull('store_base_plan'):$r->whereNull('store_base_plan')->orWhere('store_base_plan','!=',$base)))->exists();
                if($historical)throw ValidationException::withMessages([$prefix.'_'.$period.'_sku'=>'Produto pertence a outro contrato histórico, ciclo ou plano-base.']);
                // Pending intentions also own the product mapping until provider verification.
                $pending=DB::table('tenants')->whereNotNull('store_checkout_snapshot')
                    ->where('store_checkout_snapshot->channel',$channel)->where('store_checkout_snapshot->product_id',$sku)
                    ->where(fn($q)=>$q->where('store_checkout_snapshot->plan_id','!=',$id??0)->orWhere('store_checkout_snapshot->period','!=',$period)
                        ->when($base!==null,fn($r)=>$r->orWhereNull('store_checkout_snapshot->base_plan')->orWhere('store_checkout_snapshot->base_plan','!=',$base),fn($r)=>$r->orWhereNotNull('store_checkout_snapshot->base_plan')))->exists();
                if($pending)throw ValidationException::withMessages([$prefix.'_'.$period.'_sku'=>'Produto vinculado a uma intenção de compra pendente.']);
                $archived=DB::table('native_checkout_recoveries')->where('status','archived')->where('channel',$channel)->where('product_id',$sku)
                    ->where(fn($q)=>$q->where('plan_id','!=',$id??0)->orWhere('period','!=',$period)
                        ->orWhere(fn($r)=>$base===null?$r->whereNotNull('base_plan'):$r->whereNull('base_plan')->orWhere('base_plan','!=',$base)))->exists();
                if($archived)throw ValidationException::withMessages([$prefix.'_'.$period.'_sku'=>'Produto pertence a uma intenção arquivada. Preserve o contrato histórico.']);
            }
            if(($m||$a)&&empty($v['monthly_cents']))throw ValidationException::withMessages(['monthly_cents'=>'Produto nativo exige plano pago.']);
            if($a&&empty($v['annual_cents']))throw ValidationException::withMessages(['annual_cents'=>'Defina o valor anual para o produto.']);
        }
        foreach(['monthly','annual'] as $period)if((bool)($v['google_'.$period.'_sku']??null)!==(bool)($v['google_'.$period.'_base_plan']??null))throw ValidationException::withMessages(['google_'.$period.'_base_plan'=>'Informe produto e plano-base em conjunto.']);
    }
    private static function prefix(string $channel):string{return $channel==='google_play'?'google':'apple';}
    public static function offers(string $channel):array {
        $prefix=self::prefix($channel);$out=[];
        foreach(DB::table('saas_plans')->where('available',true)->where('monthly_cents','>',0)->get() as $p)foreach(['monthly','annual'] as $period){
            $sku=$p->{$prefix.'_'.$period.'_sku'};$base=$prefix==='google'?$p->{'google_'.$period.'_base_plan'}:null;
            $price=$period==='annual'?$p->annual_cents:$p->monthly_cents;
            if($sku&&$price&&($prefix!=='google'||$base)){
                $offer=['plan_id'=>(int)$p->id,'name'=>$p->name,'period'=>$period,'product_id'=>$sku,'base_plan'=>$base,'contract_cents'=>(int)$price,'vehicle_limit'=>$p->vehicle_limit===null?null:(int)$p->vehicle_limit,'photo_limit'=>$p->photo_limit===null?null:(int)$p->photo_limit];
                $offer['offer_digest']=hash('sha256',json_encode($offer,JSON_THROW_ON_ERROR));
                $out[]=$offer;
            }
        }
        return $out;
    }
    private static function webConflict(int $tenant):bool {
        return DB::table('saas_subscriptions')->where('tenant_id',$tenant)->whereIn('environment',['production','test'])
            ->where(fn($q)=>$q->where('paid_until','>',now())->orWhereNotIn('status',['cancelled','expired']))->exists();
    }
    public function prepare(Request $request,int $tenant,string $channel,string $sku,?int $expectedCents=null,?string $digest=null):array {
        abort_unless(self::enabled()&&NativeStoreVerifier::configured($channel),503);
        return DB::transaction(function()use($request,$tenant,$channel,$sku,$expectedCents,$digest){
            self::lockManager($request,$tenant);
            $row=DB::table('tenants')->where('id',$tenant)->lockForUpdate()->firstOrFail();
            abort_unless(DB::table('saas_commercial_settings')->where('id',1)->value('checkout_enabled'),503);
            abort_if(self::webConflict($tenant)||self::hasOpen($tenant)||self::reservationActive($tenant),409,'Já existe contratação ou período pago. Consulte seu histórico.');
            // Serialize with catalog edits; snapshot price, period and quotas before the store opens.
            DB::table('saas_commercial_settings')->where('id',1)->lockForUpdate()->firstOrFail();
            abort_unless(DB::table('saas_commercial_settings')->where('id',1)->value('checkout_enabled'),503);
            $offer=collect(self::offers($channel))->firstWhere('product_id',$sku);
            abort_unless($offer,422,'Produto indisponível.');
            abort_if($expectedCents!==null&&$expectedCents!==$offer['contract_cents'],409,'Condições alteradas. Atualize o catálogo.');
            abort_if($digest!==null&&!hash_equals($offer['offer_digest'],$digest),409,'Condições alteradas. Atualize o catálogo.');
            $snapshot=['channel'=>$channel]+$offer;
            // An expired local lease does not prove that the store did not charge.
            // Only retry the identical offer until a verified purchase resolves it.
            abort_if(NativeCheckoutRecovery::pending($row)!==null,409,'Recuperação solicitada. Restaure compras ou aguarde a revisão.');
            $prior=self::checkoutSnapshot($row);
            abort_if($prior!==null&&!self::sameSnapshot($prior,$snapshot),409,'Existe uma intenção anterior não conciliada. Restaure compras ou consulte suporte.');
            $account=$row->store_account_token??(string)Str::uuid();
            DB::table('tenants')->where('id',$tenant)->update(['store_account_token'=>$account,'store_checkout_until'=>now()->addMinutes(30),'store_checkout_channel'=>$channel,'store_checkout_snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR)]);
            return ['account_token'=>$account,'product_id'=>$sku,'environment'=>'native_test','contract_cents'=>$offer['contract_cents'],'period'=>$offer['period'],'base_plan'=>$offer['base_plan'],'offer_digest'=>$offer['offer_digest']];
        },3);
    }
    public static function catalogFor(int $tenant,string $channel):array {
        $row=DB::table('tenants')->where('id',$tenant)->firstOrFail();
        $prior=self::checkoutSnapshot($row);$offers=self::offers($channel);
        if($prior!==null)$offers=array_values(array_filter($offers,fn($offer)=>self::sameSnapshot($prior,['channel'=>$channel]+$offer)));
        $reserved=self::reservationActive($tenant);
        $recovery=NativeCheckoutRecovery::current($tenant);
        return ['offers'=>$offers,'checkout_state'=>$reserved?'reserved':($prior!==null?(count($offers)?'retry_same_offer':'restore_required'):'idle'),
            'recovery'=>$recovery,'can_prepare'=>$recovery===null&&!$reserved&&count($offers)>0&&!self::hasOpen($tenant)&&!self::webConflict($tenant)&&((bool)DB::table('saas_commercial_settings')->where('id',1)->value('checkout_enabled'))];
    }
    // MySQL JSON normalizes object key order. Preserve strict values and digest, not serialization order.
    public static function sameSnapshot(array $left,array $right):bool {
        ksort($left,SORT_STRING);ksort($right,SORT_STRING);
        return $left===$right;
    }
    public static function checkoutSnapshot(object $tenant):?array {
        if(($tenant->store_checkout_snapshot??null)===null)return null;
        $data=json_decode($tenant->store_checkout_snapshot,true,16,JSON_THROW_ON_ERROR);
        abort_unless(is_array($data)&&isset($data['channel'],$data['product_id'],$data['plan_id'],$data['period'],$data['contract_cents'],$data['name'])&&array_key_exists('base_plan',$data)&&array_key_exists('vehicle_limit',$data)&&array_key_exists('photo_limit',$data),409,'Intenção de loja inválida. Procure suporte.');
        return $data;
    }
    private static function lockManager(Request $request,int $tenant): User {
        $actor=WorkspaceBillingAuthority::lock($request);
        abort_unless($tenant===\App\Support\TenantContext::requireId(),403);
        return $actor;
    }
    public function sync(int $tenant,string $channel,string $reference,?Request $request=null):array {
        abort_unless(self::enabled(),503);
        return DB::transaction(function()use($tenant,$channel,$reference,$request){
            $actor=$request?self::lockManager($request,$tenant):null;
            $row=DB::table('tenants')->where('id',$tenant)->lockForUpdate()->firstOrFail();
            abort_unless($row->store_account_token || DB::table('native_checkout_recoveries')->where('tenant_id',$tenant)->where('status','archived')->exists(),422,'Compra sem vínculo anterior com este espaço.');
            // A replaced Google token must never resurrect rights, even if the provider is temporarily unavailable.
            if($channel==='google_play'){
                $retired=DB::table('saas_subscriptions')->where('environment','native_test')->where('provider_id',hash('sha256','google:'.$reference))->whereNotNull('superseded_by_subscription_id')->lockForUpdate()->first();
                if($retired){abort_unless((int)$retired->tenant_id===$tenant,403);return ['id'=>$retired->id,'status'=>'superseded','paid_until'=>null,'complete_purchase'=>false,'environment'=>'native_test'];}
            }
            $v=$this->verifier->verify($channel,$reference);
            $currentAccount=$row->store_account_token && hash_equals(strtolower($row->store_account_token),strtolower($v['account']));
            $archived=$currentAccount?null:NativeCheckoutRecovery::archived($tenant,$v['account']);
            abort_unless($currentAccount||$archived,403,'Compra pertence a outro espaço.');
            $existing=DB::table('saas_subscriptions')->where('environment','native_test')->where('provider_id',$v['key'])->lockForUpdate()->first();
            abort_if($existing&&(int)$existing->tenant_id!==$tenant,403);
            $predecessor=null;
            if(!empty($v['linked_reference'])){
                abort_unless($channel==='google_play' && is_string($v['linked_reference']) && $v['linked_reference']!==$reference,422);
                $predecessor=DB::table('saas_subscriptions')->where('environment','native_test')->where('channel','google_play')
                    ->where('provider_id',hash('sha256','google:'.$v['linked_reference']))->lockForUpdate()->first();
                abort_unless($predecessor && (int)$predecessor->tenant_id===$tenant,409,'Assinatura anterior não vinculada a este espaço.');
                abort_if($predecessor->superseded_by_subscription_id!==null && $predecessor->superseded_by_subscription_id!==($existing->id??null),409,'Contrato anterior já substituído.');
                // Pending replacement is recorded without retiring previous rights. Reconciliation can retry it.
                if($v['paid_until'] && !$predecessor->superseded_by_subscription_id){
                    $old=$this->verifier->verify('google_play',$v['linked_reference']);
                    abort_unless(( ($row->store_account_token && hash_equals(strtolower($row->store_account_token),strtolower($old['account']))) || NativeCheckoutRecovery::archived($tenant,$old['account'])!==null ) &&
                        $old['key']===$predecessor->provider_id && $old['product']===$predecessor->store_product_id &&
                        $old['base_plan']===$predecessor->store_base_plan,409,'Vínculo anterior divergente.');
                    abort_unless($old['paid_until']===null && $old['status']==='expired',409,'O término do contrato anterior ainda não foi confirmado.');
                }
            }
            $other=DB::table('saas_subscriptions')->where('tenant_id',$tenant)->where('environment','native_test')
                ->when($existing,fn($q)=>$q->where('id','!=',$existing->id))
                ->when($predecessor,fn($q)=>$q->where('id','!=',$predecessor->id));
            // A pending/conflicting attempt cannot revoke the incumbent paid contract.
            $incumbent=$existing && $existing->paid_until && $existing->paid_until>now()->toDateTimeString() && $existing->status!=='conflict';
            $conflict=!$incumbent && (($archived && self::checkoutSnapshot($row)!==null)||self::webConflict($tenant)||(clone $other)->where(function($q)use($incumbent,$existing){
                $q->where('paid_until','>',now());
                if(!$incumbent && !$existing) $q->orWhereIn('status',['pending','active','paused','conflict']);
                elseif(!$incumbent) $q->orWhereIn('status',['pending','active','paused']);
            })->exists());
            if($existing){
                abort_unless($existing->channel===$channel&&$existing->store_product_id===$v['product']&&$existing->store_base_plan===$v['base_plan'],409,'Produto alterado; requer reconciliação.');
                $id=$existing->id;
                // Reconciliation may revoke or shorten rights; no monotonic extension from stale callbacks.

            }else{
                $snapshot=$archived?json_decode($archived->snapshot,true,16,JSON_THROW_ON_ERROR):self::checkoutSnapshot($row);
                if($snapshot!==null){
                    abort_unless($snapshot['channel']===$channel&&$snapshot['product_id']===$v['product']&&$snapshot['base_plan']===$v['base_plan'],409,'Compra diverge da intenção registrada.');
                    $offer=$snapshot;
                }else{
                    // Compatibility for accounts linked before the new snapshot migration.
                    $offer=collect(self::offers($channel))->first(fn($o)=>$o['product_id']===$v['product']&&$o['base_plan']===$v['base_plan']);
                }
                abort_unless($offer,422,'Produto sem mapeamento vigente.');
                $p=DB::table('saas_plans')->where('id',$offer['plan_id'])->firstOrFail();
                $period=$offer['period'];$total=$offer['contract_cents'];
                $id=(string)Str::uuid();

                DB::table('saas_subscriptions')->insert(['id'=>$id,'tenant_id'=>$tenant,'plan_id'=>$p->id,'channel'=>$channel,'environment'=>'native_test','provider_id'=>$v['key'],
                    'store_product_id'=>$v['product'],'store_base_plan'=>$v['base_plan'],'store_reference_ciphertext'=>Crypt::encryptString($v['reference']),
                    'billing_period'=>$period,'contract_cents'=>$total,'monthly_cents'=>$period==='annual'?(int)round($total/12):$total,
                    'plan_name_snapshot'=>$offer['name'],'vehicle_limit_snapshot'=>$offer['vehicle_limit'],'photo_limit_snapshot'=>$offer['photo_limit'],'snapshot_at'=>now(),'status'=>'pending','created_at'=>now(),'updated_at'=>now()]);
            }
            if(!$conflict&&$v['paid_until']&&$channel==='google_play'&&!$v['acknowledged'])$this->verifier->acknowledgeGoogle($v['reference'],$v['product']);
            if($predecessor && !$predecessor->superseded_by_subscription_id && !$conflict && $v['paid_until']){
                DB::table('saas_subscriptions')->where('id',$predecessor->id)->update(['status'=>'superseded','paid_until'=>null,'superseded_by_subscription_id'=>$id,'store_verified_at'=>now(),'updated_at'=>now()]);
                DB::table('saas_billing_audits')->insert(['actor_id'=>$actor?->id,'event'=>'native_store_replaced','resource'=>'subscription','resource_id'=>$predecessor->id,'before_json'=>json_encode(['status'=>$predecessor->status,'paid_until'=>$predecessor->paid_until],JSON_THROW_ON_ERROR),'after_json'=>json_encode(['status'=>'superseded','replacement_id'=>$id],JSON_THROW_ON_ERROR),'reason'=>'Substituição confirmada pelo Google Play sandbox','created_at'=>now()]);
            }
            $status=$conflict && $v['paid_until']?'conflict':$v['status'];$until=$conflict?null:$v['paid_until'];
            DB::table('saas_subscriptions')->where('id',$id)->update(['status'=>$status,'paid_until'=>$until,'store_verified_at'=>now(),'updated_at'=>now()]);
            if(!$existing||$existing->status!==$status||($existing->paid_until??null)!==($until?->toDateTimeString())){
                DB::table('saas_billing_audits')->insert(['actor_id'=>$actor?->id,'event'=>'native_store_synced','resource'=>'subscription','resource_id'=>$id,
                    'before_json'=>$existing?json_encode(['status'=>$existing->status,'paid_until'=>$existing->paid_until],JSON_THROW_ON_ERROR):null,
                    'after_json'=>json_encode(['status'=>$status,'paid_until'=>$until?->toDateTimeString(),'channel'=>$channel,'environment'=>'native_test'],JSON_THROW_ON_ERROR),
                    'reason'=>'Consulta direta ao provedor em sandbox','created_at'=>now()]);
            }
            // Restoring an existing contract must not consume a different pending purchase.
            $snapshot=self::checkoutSnapshot($row);
            if(!$archived&&!$existing&&$snapshot!==null&&$snapshot['channel']===$channel&&$snapshot['product_id']===$v['product']&&$snapshot['base_plan']===$v['base_plan']){
                NativeCheckoutRecovery::markReconciled($row);
                DB::table('tenants')->where('id',$tenant)->update(['store_checkout_until'=>null,'store_checkout_channel'=>null,'store_checkout_snapshot'=>null]);
            }elseif(!$archived&&$snapshot===null){
                DB::table('tenants')->where('id',$tenant)->where('store_checkout_channel',$channel)->update(['store_checkout_until'=>null,'store_checkout_channel'=>null]);
            }
            return ['id'=>$id,'status'=>$status,'paid_until'=>$until?->toIso8601String(),'complete_purchase'=>!$conflict&&$until!==null,'environment'=>'native_test'];
        },3);
    }
    public function reconcile(int $limit=25):array {
        $result=['selected'=>0,'checked'=>0,'failed'=>0,'skipped'=>0];if(!self::enabled())return $result;
        $limit=max(1,min(100,$limit));$cutoff=now()->subMinutes(15);
        $eligible=DB::table('saas_subscriptions')->where('environment','native_test')->whereNull('superseded_by_subscription_id')->whereNotNull('store_reference_ciphertext')
            ->where(fn($q)=>$q->whereIn('status',['pending','active','paused','conflict'])->orWhere('paid_until','>',now())->orWhere('created_at','>=',now()->subDays(30)))
            ->where(fn($q)=>$q->whereNull('native_reconcile_attempted_at')->orWhere('native_reconcile_attempted_at','<=',$cutoff));
        $rows=(clone $eligible)->orderByRaw('CASE WHEN native_reconcile_attempted_at IS NULL THEN 0 ELSE 1 END')->orderBy('native_reconcile_attempted_at')->orderBy('id')->limit($limit)->get();
        $result['selected']=$rows->count();
        foreach($rows as $row){
            $claimedAt=now()->toDateTimeString();
            // Atomic lease: overlapping scheduler/CLI invocations cannot claim the same row.
            $claimed=(clone $eligible)->where('id',$row->id)->update(['native_reconcile_attempted_at'=>$claimedAt,'native_reconcile_outcome'=>'claimed']);
            if(!$claimed){$result['skipped']++;continue;}
            try{
                $this->sync((int)$row->tenant_id,$row->channel,Crypt::decryptString($row->store_reference_ciphertext));
                $outcome='verified';$result['checked']++;
            }catch(\Throwable){$outcome='failed';$result['failed']++;}
            DB::table('saas_subscriptions')->where('id',$row->id)->where('environment','native_test')->where('native_reconcile_attempted_at',$claimedAt)->update(['native_reconcile_outcome'=>$outcome]);
        }
        return $result;
    }
}
