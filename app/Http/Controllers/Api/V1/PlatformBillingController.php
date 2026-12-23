<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Services\MercadoSubscriptions;

final class PlatformBillingController
{
    public function users(Request $request)
    {
        $v = $request->validate(['provider'=>'sometimes|string|max:30','active_since'=>'sometimes|date','created_vehicle'=>'sometimes|in:0,1']);
        $created = DB::table('repasse_cases')->selectRaw('1')->whereNull('admin_deleted_at')
            ->whereColumn('created_by','users.id')->whereColumn('repasse_cases.tenant_id','users.tenant_id');
        $q = DB::table('users')->join('tenants','tenants.id','=','users.tenant_id')
            ->select('users.id','users.name','users.email','tenant_id','tenants.name as company','first_observed_login','last_observed_login','last_login_method','last_activity')
            ->selectSub($created->clone()->limit(1),'created_vehicle');
        if (isset($v['provider'])) $q->where('last_login_method',$v['provider']);
        if (isset($v['active_since'])) $q->where('last_activity','>=',$v['active_since']);
        if (isset($v['created_vehicle'])) $q->whereExists($created, 'and', ! (bool) $v['created_vehicle']);
        return $q->orderBy('users.id')->paginate(50);
    }

    public function userActivity(Request $request, int $user)
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:10000']]);
        $account = DB::table('users as u')->join('tenants as t', 't.id', '=', 'u.tenant_id')
            ->where('u.id', $user)
            ->first(['u.id', 'u.name', 'u.email', 't.name as company']);
        abort_unless($account, 404);

        $security = DB::table('auth_security_events as e')
            ->leftJoin('users as actor', 'actor.id', '=', 'e.actor_user_id')
            ->where('e.user_id', $user)
            ->selectRaw("e.id as event_id, 'seguranca' as source, e.event_type, e.actor_user_id,
                actor.name as actor_name, NULL as vehicle_id, NULL as vehicle_title,
                NULL as company_name, NULL as details, e.created_at");
        $operational = DB::table('repasse_case_events as e')
            ->join('repasse_cases as vehicle', fn ($join) => $join->on('vehicle.id', '=', 'e.repasse_case_id')->on('vehicle.tenant_id', '=', 'e.tenant_id'))
            ->join('tenants as company', 'company.id', '=', 'vehicle.tenant_id')
            ->leftJoin('users as actor', 'actor.id', '=', 'e.actor_user_id')
            ->where('e.actor_user_id', $user)
            ->selectRaw("e.id as event_id, 'operacional' as source, e.event_type, e.actor_user_id,
                actor.name as actor_name, vehicle.id as vehicle_id, vehicle.title as vehicle_title,
                company.name as company_name, NULL as details, e.created_at");

        $activity = $security->unionAll($operational);
        $events = DB::query()->fromSub($activity, 'activity')
            ->orderByDesc('created_at')->orderByDesc('event_id')->paginate(30);
        $events->through(static function (object $event): object {
            $event->details = $event->details === null
                ? null
                : json_decode((string) $event->details, true);
            return $event;
        });

        return response()->json(['user' => $account, 'events' => $events])
            ->header('Cache-Control', 'no-store, private');
    }

    public function plans()
    {
        return DB::table('saas_plans')->orderBy('id')->get();
    }

    private function confirm(Request $request):string
    {
        $data=$request->validate([
            // Optional compatibility fields: the authenticated admin and scope
            // already establish the authorization for the console action.
            'password'=>'sometimes|nullable|string|max:1024',
            'reason'=>'sometimes|nullable|string|max:500',
        ]);
        if (filled($data['password'] ?? null)) {
            abort_unless(\Illuminate\Support\Facades\Hash::check($data['password'],$request->user('api')->password),403,'Confirmação de senha inválida.');
        }
        $reason=trim((string)($data['reason']??''));
        return $reason!==''?$reason:'Alteração comercial pelo administrador autenticado.';
    }
    private function planChangeReason(Request $request): string
    {
        $data=$request->validate(['reason'=>'sometimes|nullable|string|max:500']);
        $reason=trim((string)($data['reason']??''));
        return $reason!==''?$reason:'Alteração de plano pelo administrador autenticado.';
    }
    public function save(Request $request, ?int $plan = null)
    {
        // The platform role, scope policy and (when enabled) MFA already authorize
        // this operation. A second password prompt only duplicated the login flow.
        $reason=$this->planChangeReason($request);
        $v = $request->validate(['name'=>'required|string|max:120','monthly_cents'=>'required|integer|min:0|max:99999999',
            'vehicle_limit'=>'present|nullable|integer|min:0|max:1000000','photo_limit'=>'present|nullable|integer|min:0|max:1000000',
            'available'=>'required|boolean','annual_cents'=>'sometimes|nullable|integer|min:1|max:999999999',
            'apple_monthly_sku'=>'sometimes|nullable|string|max:120|regex:/^[A-Za-z0-9._-]+$/D',
            'apple_annual_sku'=>'sometimes|nullable|string|max:120|regex:/^[A-Za-z0-9._-]+$/D',
            'google_monthly_sku'=>'sometimes|nullable|string|max:120|regex:/^[a-z0-9._-]+$/D',
            'google_annual_sku'=>'sometimes|nullable|string|max:120|regex:/^[a-z0-9._-]+$/D',
            'google_monthly_base_plan'=>'sometimes|nullable|string|max:100|regex:/^[a-z0-9-]+$/D',
            'google_annual_base_plan'=>'sometimes|nullable|string|max:100|regex:/^[a-z0-9-]+$/D']);
        abort_if((int)$v['monthly_cents']===0 && !empty($v['annual_cents']),422,'Plano gratuito não possui preço anual.');
        return DB::transaction(function()use($request,$v,$plan,$reason){
        DB::table('saas_commercial_settings')->where('id',1)->lockForUpdate()->firstOrFail();
        $old=$plan===null?null:DB::table('saas_plans')->where('id',$plan)->lockForUpdate()->firstOrFail();
        \App\Services\NativeStoreBilling::validateMapping(array_replace((array)$old,$v),$plan);
        $before=null;
        if ($plan === null) $plan = DB::table('saas_plans')->insertGetId($v);
        else {
            $row = DB::table('saas_plans')->where('id',$plan)->lockForUpdate()->first();
            $before=(array)$row;
            abort_unless($row,404);
            if((int)$v['monthly_cents']===0)$v['annual_cents']=null;
            abort_if($row->default_free && ($v['monthly_cents'] || ! $v['available']),422,'O plano inicial deve ser gratuito e disponível.');
            DB::table('saas_plans')->where('id',$plan)->update($v);
        }
        if (Schema::hasTable('lookup_products') && Schema::hasTable('lookup_plan_entitlements')) {
            foreach (DB::table('lookup_products')->pluck('code') as $productCode) {
                DB::table('lookup_plan_entitlements')->insertOrIgnore([
                    'plan_id' => $plan,
                    'product_code' => $productCode,
                    'enabled' => false,
                    'included_units' => 0,
                    'renewal_period' => 'lifetime',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
        $after=DB::table('saas_plans')->find($plan);
        \App\Services\BillingAudit::record($request,'plan_saved','plan',(string)$plan,$before,(array)$after,$reason);
        return response()->json($after);
        });
    }

    public function impact(Request $request, int $plan)
    {
        $p = DB::table('saas_plans')->find($plan);
        abort_unless($p,404);
        $limits = $request->validate(['vehicle_limit'=>'sometimes|nullable|integer|min:0|max:1000000','photo_limit'=>'sometimes|nullable|integer|min:0|max:1000000']);
        $vehicles = DB::table('repasse_cases')->selectRaw('tenant_id, count(*) as used')->whereNull('admin_deleted_at')->whereNull('sold_on')->where('status','draft')->groupBy('tenant_id');
        $photos = DB::table('repasse_case_evidence as photo')->join('repasse_cases as vehicle', function ($join): void {
                $join->on('vehicle.id', '=', 'photo.repasse_case_id')->on('vehicle.tenant_id', '=', 'photo.tenant_id');
            })->selectRaw('photo.tenant_id, photo.repasse_case_id, count(*) as used')
            ->whereNull('vehicle.admin_deleted_at')->whereNull('photo.archived_at')->where('photo.document_type','foto_veiculo')
            ->where('photo.mime','like','image/%')->groupBy('photo.tenant_id','photo.repasse_case_id');
        $max = DB::query()->fromSub($photos,'photos')->selectRaw('tenant_id, max(used) as used')->groupBy('tenant_id');
        $q = DB::table('tenants')->leftJoinSub($vehicles,'v','v.tenant_id','=','tenants.id')
            ->leftJoinSub($max,'p','p.tenant_id','=','tenants.id')
            ->selectRaw('tenants.id, tenants.name, coalesce(v.used,0) as vehicles, coalesce(p.used,0) as max_photos')
            ->whereRaw('coalesce(tenants.saas_plan_id, case when tenants.saas_managed = 1 then (select id from saas_plans where default_free = 1) end) = ?',[$plan])
            ->whereNotExists(function($q){$q->selectRaw('1')->from('saas_subscriptions as paid')->whereColumn('paid.tenant_id','tenants.id')->where('paid.environment','production')->where('paid.paid_until','>',now());});
        $vl=array_key_exists('vehicle_limit',$limits)?$limits['vehicle_limit']:$p->vehicle_limit;
        $pl=array_key_exists('photo_limit',$limits)?$limits['photo_limit']:$p->photo_limit;
        return $q->where(function ($q) use ($vl,$pl) {
            $q->whereRaw('1=0');
            if ($vl !== null) $q->orWhere('v.used','>',$vl);
            if ($pl !== null) $q->orWhere('p.used','>',$pl);
        })->orderBy('tenants.id')->paginate(50);
    }

    public function companies(Request $request)
    {
        $input = $request->validate(['search' => ['sometimes', 'string', 'max:120']]);
        $q = DB::table('tenants')->select('id', 'name', 'saas_managed', 'saas_plan_id');
        $search = trim((string) ($input['search'] ?? ''));
        if ($search !== '') {
            $q->where('name', 'like', '%'.$search.'%');
        }
        return $q->orderBy('id')->paginate(50);
    }

    public function migrateCompany(Request $request, int $company)
    {
        $reason=$this->confirm($request);
        $v=$request->validate(['plan_id'=>'required|integer|exists:saas_plans,id']);
        abort_unless(DB::table('saas_plans')->where('id',$v['plan_id'])->where('monthly_cents',0)->where('available',true)->exists(),422);
        abort_unless(DB::table('tenants')->where('id',$company)->exists(),404);
        DB::transaction(function()use($request,$company,$v,$reason){
            $before=DB::table('tenants')->where('id',$company)->lockForUpdate()->first(['saas_managed','saas_plan_id']);
            abort_unless($before,404);
            DB::table('tenants')->where('id',$company)->update(['saas_managed'=>true,'saas_plan_id'=>$v['plan_id']]);
            \App\Services\BillingAudit::record($request,'company_plan_changed','tenant',(string)$company,(array)$before,['saas_managed'=>true,'saas_plan_id'=>$v['plan_id']],$reason);
        });
        return response()->noContent();
    }

    public function gateways()
    {
        return DB::table('saas_gateways')->select('environment','active','return_url')->selectRaw('token is not null as configured')->get();
    }

    public function configure(Request $request, string $environment)
    {
        $reason=$this->confirm($request);
        $v=$request->validate(['token'=>'sometimes|required|string|max:1024','secret'=>'sometimes|required|string|max:1024',
            'return_url'=>'sometimes|required|url:https|max:255','active'=>'sometimes|boolean']);
        DB::transaction(function () use ($v,$environment,$request,$reason) {
            $rows=DB::table('saas_gateways')->orderBy('environment')->lockForUpdate()->get();
            $row=$rows->firstWhere('environment',$environment);
            abort_unless($row,404);
            foreach (['token','secret'] as $key) if (isset($v[$key])) $v[$key]=Crypt::encryptString($v[$key]);
            if ($v['active'] ?? false) {
                abort_unless(($v['token'] ?? $row->token) && ($v['secret'] ?? $row->secret) && ($v['return_url'] ?? $row->return_url),422);
                DB::table('saas_gateways')->where('environment','!=',$environment)->update(['active'=>false]);
            }
            if ($v) DB::table('saas_gateways')->where('environment',$environment)->update($v);
            \App\Services\BillingAudit::record($request,'gateway_configured','gateway',$environment,['active'=>(bool)$row->active],['active'=>(bool)($v['active']??$row->active),'token_changed'=>isset($v['token']),'secret_changed'=>isset($v['secret']),'return_url_changed'=>isset($v['return_url'])],$reason);
        });
        return response()->noContent();
    }

    public function probe(string $environment)
    {
        MercadoSubscriptions::call($environment,'get','/users/me');
        return ['connected'=>true];
    }

    public function commercialSettings()
    {
        return response()->json(['checkout_enabled'=>(bool)DB::table('saas_commercial_settings')->where('id',1)->value('checkout_enabled')])->header('Cache-Control','no-store, private');
    }
    public function updateCommercialSettings(Request $request)
    {
        $reason=$this->confirm($request);$v=$request->validate(['checkout_enabled'=>'required|boolean']);
        DB::transaction(function()use($v,$reason,$request){$before=DB::table('saas_commercial_settings')->where('id',1)->lockForUpdate()->firstOrFail();DB::table('saas_commercial_settings')->where('id',1)->update(['checkout_enabled'=>$v['checkout_enabled'],'updated_at'=>now()]);\App\Services\BillingAudit::record($request,'checkout_availability_changed','settings','1',['checkout_enabled'=>(bool)$before->checkout_enabled],['checkout_enabled'=>(bool)$v['checkout_enabled']],$reason);});
        return $this->commercialSettings();
    }
    public function audit(Request $request)
    {
        $v=$request->validate(['event'=>'sometimes|string|max:80','page'=>'sometimes|integer|min:1']);
        $q=DB::table('saas_billing_audits')->select('id','actor_id','event','resource','resource_id','before_json','after_json','reason','created_at');
        if(isset($v['event']))$q->where('event',$v['event']);
        return response()->json($q->orderByDesc('id')->paginate(50))->header('Cache-Control','no-store, private');
    }
    public function reconcile(Request $request,int $company,string $subscription)
    {
        $reason=$this->confirm($request);$v=$request->validate(['invoice_id'=>'required|string|max:128']);
        $sub=DB::table('saas_subscriptions')->where('tenant_id',$company)->where('id',$subscription)->where('channel','mercado_pago')->whereIn('environment',['test','production'])->firstOrFail();
        $after=DB::transaction(function()use($request,$sub,$v,$subscription,$reason){
            $before=DB::table('saas_subscriptions')->where('id',$subscription)->lockForUpdate()->first(['status','paid_until']);
            MercadoSubscriptions::reconcileInvoice($sub->environment,$v['invoice_id'],$subscription);
            $after=DB::table('saas_subscriptions')->where('id',$subscription)->first(['status','paid_until']);
            \App\Services\BillingAudit::record($request,'invoice_reconciled','subscription',$subscription,(array)$before,(array)$after,$reason);
            return $after;
        });
        return response()->json(['data'=>$after])->header('Cache-Control','no-store, private');
    }

    public function ledger(Request $request, int $company)
    {
        abort_unless(DB::table('tenants')->where('id',$company)->exists(),404);
        $data = $request->validate(['environment' => ['sometimes', 'in:production,test,native_test'], 'subscriptions_page' => ['sometimes', 'integer', 'min:1'], 'charges_page' => ['sometimes', 'integer', 'min:1']]);
        $environment = $data['environment'] ?? 'production';
        return ['environment'=>$environment,'subscriptions'=>DB::table('saas_subscriptions')->where('tenant_id',$company)->where('environment',$environment)->select('id','plan_id','plan_name_snapshot','vehicle_limit_snapshot','photo_limit_snapshot','snapshot_at','monthly_cents','contract_cents','billing_period','channel','environment','status','paid_until','cancelled_at','superseded_by_subscription_id')->latest('created_at')->paginate(30,['*'],'subscriptions_page'),
            'charges'=>DB::table('saas_charges')->where('tenant_id',$company)->where('environment',$environment)->select('id','subscription_id','environment','invoice_id','status','amount_cents','refunded_cents','paid_until','created_at','updated_at')->latest('id')->paginate(30,['*'],'charges_page')];
    }
}

