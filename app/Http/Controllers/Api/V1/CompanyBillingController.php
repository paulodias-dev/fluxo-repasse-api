<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\CompanyPlan;
use App\Services\WorkspaceBillingAuthority;
use App\Services\MercadoSubscriptions;
use App\Support\TenantContext;
use App\Support\TenantDB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class CompanyBillingController
{
    public function overview(Request $request)
    {
        $data=$request->validate(['vehicle_id'=>'sometimes|integer|min:1']);
        $case=$data['vehicle_id'] ?? null;
        if ($case) TenantDB::table('repasse_cases')->where('id',$case)->firstOrFail();
        $tenant=TenantContext::requireId();
        $admin=WorkspaceBillingAuthority::canManage($request->user('api'),$tenant);
        $webEnvironments=WorkspaceBillingAuthority::webEnvironments($request->user('api'),$tenant);
        $subs=DB::table('saas_subscriptions')->where('tenant_id',$tenant);
        $subs->whereIn('environment',\App\Services\NativeStoreBilling::visibleEnvironments());
        $paid=CompanyPlan::paid($tenant)->first(['id','plan_id','status','paid_until','monthly_cents','environment','billing_period','contract_cents','channel']);
        $latest=(clone $subs)->orderByDesc('created_at')->orderByDesc('id')->first(['id','plan_id','status','paid_until','monthly_cents','environment','billing_period','contract_cents','channel']);
        $open=(clone $subs)->whereNotIn('status',['cancelled','expired','superseded'])->orderByDesc('created_at')->first(['id','plan_id','status','paid_until','monthly_cents','environment','billing_period','contract_cents','channel']);
        $display=$open??$paid??$latest;
        $rightsState=$paid ? ($paid->status==='cancelled'?'paid_cancelled':'paid')
            : (!$display?'no_subscription':($display->status==='conflict'?'conflict':(in_array($display->status,['cancelled','expired','superseded'],true)?'no_paid_rights':'awaiting_confirmation')));
        $offers=DB::table('saas_plans')->where('available',true)->orderBy('monthly_cents')->get();
        if (Schema::hasTable('lookup_plan_entitlements') && Schema::hasTable('lookup_products')) {
            $entitlements=DB::table('lookup_plan_entitlements as entitlement')
                ->join('lookup_products as product','product.code','=','entitlement.product_code')
                ->whereIn('entitlement.plan_id',$offers->pluck('id'))
                ->where('entitlement.enabled',true)
                ->get(['entitlement.plan_id','entitlement.product_code','entitlement.included_units','entitlement.renewal_period','product.name']);
            $offers=$offers->map(function (object $offer) use ($entitlements): object {
                $offer->lookup_entitlements=$entitlements->where('plan_id',$offer->id)->values()->map(fn (object $item): array => [
                    'product_code'=>$item->product_code,
                    'name'=>$item->name,
                    'included_units'=>(int)$item->included_units,
                    'renewal_period'=>$item->renewal_period,
                ])->all();
                return $offer;
            });
        }
        $creditCheckoutAvailable=$admin
            && (bool)DB::table('saas_commercial_settings')->where('id',1)->value('checkout_enabled')
            && DB::table('saas_gateways')->where('active',true)->whereNotNull('token')->whereNotNull('secret')->whereNotNull('return_url')->whereIn('environment',$webEnvironments)->exists();
        return response()->json(['rights_state'=>$rightsState,'plan'=>CompanyPlan::current(),'active_vehicles'=>CompanyPlan::vehicles(),
            'vehicle_photos'=>$case ? CompanyPlan::photos($case) : null,
            'offers'=>$offers,
            'subscription'=>$display,'paid_subscription'=>$paid,'can_manage_subscription'=>$admin,
            'checkout_available'=>$admin && (bool)DB::table('saas_commercial_settings')->where('id',1)->value('checkout_enabled') && DB::table('saas_gateways')->where('active',true)->whereNotNull('token')->whereNotNull('secret')->whereNotNull('return_url')->whereIn('environment',$webEnvironments)->exists(),
            'credit_purchase_available'=>$creditCheckoutAvailable,
            'native_purchase_available'=>$admin && \App\Services\NativeStoreBilling::enabled(),
            'native_checkout_pending'=>\App\Services\NativeStoreBilling::reservationActive($tenant)||\App\Services\NativeStoreBilling::unresolvedIntent($tenant),
            'native_recovery'=>$admin?\App\Services\NativeCheckoutRecovery::current($tenant):null,
            'native_checkout_restore_required'=>$admin&&\App\Services\NativeStoreBilling::unresolvedIntent($tenant)&&!\App\Services\NativeStoreBilling::reservationActive($tenant),
            'lookup'=>app(\App\Services\LookupCreditService::class)->overview($tenant),
            'workspace_id'=>$tenant,'web_checkout_test_only'=>$webEnvironments===['test']])->header('Cache-Control','no-store, private');
    }

    public function checkout(Request $request)
    {
        $v=$request->validate(['tenant_id'=>'prohibited','workspace_id'=>'prohibited','user_id'=>'prohibited','plan_id'=>'required|integer','request_key'=>'sometimes|uuid','expected_monthly_cents'=>'sometimes|integer|min:1|max:99999999','resume'=>'sometimes|boolean','billing_period'=>'sometimes|in:monthly,annual','expected_contract_cents'=>'required_if:billing_period,annual|integer|min:1|max:999999999']);
        $user=$request->user('api');
        abort_unless(WorkspaceBillingAuthority::canManage($user,TenantContext::requireId()),403);
        $sub=DB::transaction(function () use ($v,$request) {
            $tenant=TenantContext::requireId();
            $actor=WorkspaceBillingAuthority::lock($request);
            $webEnvironments=WorkspaceBillingAuthority::webEnvironments($actor,$tenant);
            $period=$v['billing_period']??'monthly';
            DB::table('tenants')->where('id',$tenant)->lockForUpdate()->firstOrFail();
            abort_if(\App\Services\NativeStoreBilling::reservationActive($tenant)||\App\Services\NativeStoreBilling::unresolvedIntent($tenant)||\App\Services\NativeStoreBilling::hasOpen($tenant),409,'Já existe uma contratação de loja em andamento.');
            if(isset($v['request_key'])){
                $prior=DB::table('saas_subscriptions')->where('tenant_id',$tenant)->where('checkout_request_key',$v['request_key'])->whereIn('environment',$webEnvironments)->where('channel','mercado_pago')->first();
                if($prior){abort_unless($prior->billing_period===$period&&(!isset($v['expected_contract_cents'])||(int)($prior->contract_cents??$prior->monthly_cents)===(int)$v['expected_contract_cents'])&&(int)$prior->plan_id===(int)$v['plan_id']&&(!isset($v['expected_monthly_cents'])||(int)$prior->monthly_cents===(int)$v['expected_monthly_cents']),409,'Intenção de contratação já utilizada.');return $prior;}
            }
            abort_if(DB::table('saas_subscriptions')->where('tenant_id',$tenant)->where('channel','mercado_pago')->where('environment','production')->whereNotIn('status',['cancelled','expired'])->exists() && $webEnvironments===['test'],409,'Contrato de produção existente; não iniciar sandbox.');
            $open=DB::table('saas_subscriptions')->where('tenant_id',$tenant)->whereIn('environment',$webEnvironments)->where('channel','mercado_pago')->whereNotIn('status',['cancelled','expired'])->first();
            if ($open) {
                abort_if($open->billing_period!==$period || (int)$open->plan_id !== (int)$v['plan_id'],409,'Já existe uma assinatura em andamento.');
                abort_if(isset($v['expected_monthly_cents'])&&(int)$open->monthly_cents!==(int)$v['expected_monthly_cents'],409,'Existe uma contratação em andamento com outro valor. Cancele-a para iniciar nova intenção.');
                abort_if(isset($v['expected_contract_cents'])&&(int)($open->contract_cents??$open->monthly_cents)!==(int)$v['expected_contract_cents'],409,'Valor contratado divergente.');
                abort_if(isset($v['request_key'])&&!($v['resume']??false),409,'Já existe uma intenção de contratação. Retome a assinatura pendente.');
                return $open;
            }
            abort_if($v['resume']??false,409,'Não existe contratação pendente para retomar.');
            abort_unless(DB::table('saas_commercial_settings')->where('id',1)->value('checkout_enabled'),503,'Novas contratações temporariamente suspensas.');
            abort_if(CompanyPlan::paid($tenant)->exists(),409,'O período pago ainda está vigente. Aguarde o término antes de contratar outro plano.');
            $p=DB::table('saas_plans')->where('id',$v['plan_id'])->where('available',true)->where('monthly_cents','>',0)->firstOrFail();
            abort_if(isset($v['expected_monthly_cents'])&&(int)$p->monthly_cents!==(int)$v['expected_monthly_cents'],409,'Preço alterado. Atualize o catálogo antes de contratar.');
            $contract=$period==='annual'?$p->annual_cents:$p->monthly_cents;
            abort_unless($contract!==null && (int)$contract>0,422,'Periodicidade indisponível para este plano.');
            abort_if(isset($v['expected_contract_cents'])&&(int)$contract!==(int)$v['expected_contract_cents'],409,'Preço alterado. Atualize o catálogo.');
            $g=DB::table('saas_gateways')->where('active',true)->whereNotNull('token')->whereNotNull('secret')->whereNotNull('return_url')->whereIn('environment',$webEnvironments)->first();
            abort_unless($g,503,'Mercado Pago não configurado.');
            $id=(string)Str::uuid();
            DB::table('saas_subscriptions')->insert(['id'=>$id,'tenant_id'=>$tenant,'plan_id'=>$p->id,'monthly_cents'=>$period==='annual'?(int)round($contract/12):$p->monthly_cents,'contract_cents'=>$contract,'billing_period'=>$period,
                'environment'=>$g->environment,'checkout_request_key'=>$v['request_key']??null,'plan_name_snapshot'=>$p->name,'vehicle_limit_snapshot'=>$p->vehicle_limit,'photo_limit_snapshot'=>$p->photo_limit,'snapshot_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
            if($g->environment==='production')\App\Services\ActivationMilestones::record($tenant,'checkout_created');
            \App\Services\BillingAudit::record($request,'checkout_created','subscription',$id,null,['plan_id'=>$p->id,'monthly_cents'=>$period==='annual'?(int)round($contract/12):$contract,'contract_cents'=>$contract,'billing_period'=>$period,'environment'=>$g->environment],'Nova intenção de contratação');
            return DB::table('saas_subscriptions')->find($id);
        });
        return DB::transaction(function () use ($sub,$user,$request) {
            $actor=WorkspaceBillingAuthority::lock($request);
            $tenant=TenantContext::requireId();
            DB::table('tenants')->where('id',$tenant)->lockForUpdate()->firstOrFail();
            $s=DB::table('saas_subscriptions')->where('id',$sub->id)->where('tenant_id',$tenant)->where('channel','mercado_pago')->whereIn('environment',WorkspaceBillingAuthority::webEnvironments($actor,$tenant))->lockForUpdate()->firstOrFail();
            abort_if(\App\Services\NativeStoreBilling::reservationActive($tenant)||\App\Services\NativeStoreBilling::unresolvedIntent($tenant)||\App\Services\NativeStoreBilling::hasOpen($tenant),409,'Contratação de loja em andamento.');
            abort_unless($s->status==='pending',409,'Somente contratação pendente pode ser retomada.');
            abort_if($s->paid_until && $s->paid_until>now()->toDateTimeString(),409,'Assinatura já vigente.');
            if (! $s->provider_id) {
                $g=DB::table('saas_gateways')->where('environment',$s->environment)->firstOrFail();
                $p=DB::table('saas_plans')->find($s->plan_id);
                // Recupera um acordo criado antes de uma resposta perdida.
                $matches=MercadoSubscriptions::call($s->environment,'get','/preapproval/search',[
                    'external_reference'=>$s->id,
                ]);
                $remote=collect($matches['results'] ?? [])->firstWhere('external_reference',$s->id);
                $remote ??= MercadoSubscriptions::call($s->environment,'post','/preapproval',[
                    'external_reference'=>$s->id,'reason'=>$s->plan_name_snapshot??$p->name,'payer_email'=>$user->email,'back_url'=>$g->return_url,
                    'status'=>'pending','auto_recurring'=>['frequency'=>$s->billing_period==='annual'?12:1,'frequency_type'=>'months',
                        'transaction_amount'=>($s->contract_cents??$s->monthly_cents)/100,'currency_id'=>'BRL'],
                ],$s->id);
                abort_unless(!empty($remote['id']) && !empty($remote['init_point']) && ($remote['external_reference']??null)===$s->id,502);
                $url=parse_url($remote['init_point']);
                abort_unless(($url['scheme']??null)==='https' && preg_match('/^(www\\.|sandbox\\.)?mercadopago\\.com(\\.br)?$/D',$url['host']??''),502);
                $s->checkout_url=$remote['init_point'];
                DB::table('saas_subscriptions')->where('id',$s->id)->update(['provider_id'=>$remote['id'],'checkout_url'=>$s->checkout_url,'updated_at'=>now()]);
            }
            return ['id'=>$s->id,'status'=>$s->status,'checkout_url'=>$s->checkout_url];
        });
    }

    public function cancel(Request $request, string $subscription)
    {
        abort_unless(WorkspaceBillingAuthority::canManage($request->user('api'),TenantContext::requireId()),403);
        $v=$request->validate(['fallback_free'=>'sometimes|boolean','tenant_id'=>'prohibited','workspace_id'=>'prohibited','user_id'=>'prohibited']);
        return DB::transaction(function () use ($subscription,$request,$v) {
            $actor=WorkspaceBillingAuthority::lock($request);
            $webEnvironments=WorkspaceBillingAuthority::webEnvironments($actor,TenantContext::requireId());
            DB::table('tenants')->where('id',TenantContext::requireId())->lockForUpdate()->firstOrFail();
            $sub=DB::table('saas_subscriptions')->where('tenant_id',TenantContext::requireId())
                ->where('id',$subscription)->whereIn('environment',$webEnvironments)->where('channel','mercado_pago')->lockForUpdate()->firstOrFail();
            if ($sub->status==='cancelled') return response()->noContent();
            abort_if($sub->status==='expired',409);
            if (!$sub->provider_id) {
                $matches=MercadoSubscriptions::call($sub->environment,'get','/preapproval/search',['external_reference'=>$sub->id]);
                $remote=collect($matches['results']??[])->firstWhere('external_reference',$sub->id);
                if($remote){abort_unless(!empty($remote['id']),502);$sub->provider_id=$remote['id'];DB::table('saas_subscriptions')->where('id',$sub->id)->update(['provider_id'=>$sub->provider_id]);}
            }
            if ($sub->provider_id) {
                $remote=MercadoSubscriptions::call($sub->environment,'put','/preapproval/'.rawurlencode($sub->provider_id),['status'=>'cancelled']);
                abort_unless(($remote['status'] ?? null) === 'cancelled',502);
            }
            DB::table('saas_subscriptions')->where('id',$sub->id)->update(['status'=>'cancelled','cancelled_at'=>now(),'updated_at'=>now()]);
            if($v['fallback_free']??false){$free=DB::table('saas_plans')->where('default_free',true)->where('available',true)->where('monthly_cents',0)->firstOrFail();DB::table('tenants')->where('id',TenantContext::requireId())->update(['saas_managed'=>true,'saas_plan_id'=>$free->id]);}
            \App\Services\BillingAudit::record($request,'subscription_cancelled','subscription',$sub->id,['status'=>$sub->status],['status'=>'cancelled','paid_until'=>$sub->paid_until,'fallback_free'=>(bool)($v['fallback_free']??false)],'Cancelamento solicitado pelo administrador do espaço');
            return response()->noContent();
        });
    }

    public function history(Request $request)
    {
        $tenant=TenantContext::requireId();
        $request->validate(['page'=>'sometimes|integer|min:1']);
        $q=DB::table('saas_subscriptions')->where('tenant_id',$tenant);
        $q->whereIn('environment',\App\Services\NativeStoreBilling::visibleEnvironments());
        return response()->json($q->select('id','plan_id','plan_name_snapshot','monthly_cents','environment','billing_period','contract_cents','channel','status','paid_until','cancelled_at','superseded_by_subscription_id','created_at')->orderByDesc('created_at')->orderByDesc('id')->paginate(20))->header('Cache-Control','no-store, private');
    }

    public function webhook(Request $request,string $environment)
    {
        MercadoSubscriptions::notify($request,$environment);
        return response()->noContent();
    }
}
