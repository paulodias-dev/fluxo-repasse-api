<?php

namespace App\Services;

use App\Support\TenantContext;
use App\Support\TenantDB;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Exceptions\HttpResponseException;

final class CompanyPlan
{
    public static function current(): ?object
    {
        return self::forTenant(TenantContext::requireId());
    }

    public static function paid(int $tenant,bool $productionOnly=false)
    {
        return DB::table('saas_subscriptions')->where('tenant_id',$tenant)
            ->where(function($q) use($productionOnly) {
                $q->where('environment','production');
                if(!$productionOnly && app()->environment(['local','testing'])) {
                    $q->orWhereIn('environment',DB::table('saas_gateways')->select('environment')->where('active',true)->where('environment','test'));
                    if (NativeStoreBilling::enabled()) $q->orWhere('environment','native_test');
                }
            })->where('paid_until','>',now())->whereNotIn('status',['superseded','conflict'])->orderByDesc('created_at')->orderByDesc('id');
    }

    public static function forTenant(int $tenant,bool $productionOnly=false): ?object
    {
        $paid=self::paid($tenant,$productionOnly)->first();
        if($paid){
            $plan=DB::table('saas_plans')->find($paid->plan_id);
            if($paid->snapshot_at!==null){
                $plan->name=$paid->plan_name_snapshot;
                $plan->vehicle_limit=$paid->vehicle_limit_snapshot;
                $plan->photo_limit=$paid->photo_limit_snapshot;
            }
            $plan->monthly_cents=$paid->monthly_cents;
            $plan->annual_cents=$paid->billing_period==='annual'?($paid->contract_cents??null):null;
            return $plan;
        }
        $id = DB::table('tenants')->where('id', $tenant)->value('saas_plan_id');
        if ($id === null && DB::table('tenants')->where('id',$tenant)->value('saas_managed')) {
            return DB::table('saas_plans')->where('default_free',true)->firstOrFail();
        }
        return DB::table('saas_plans')->where('id', $id)->first();
    }

    public static function vehicles(): int
    {
        return TenantDB::table('repasse_cases')->whereNull('admin_deleted_at')
            ->where('status','draft')->whereNull('sold_on')->count();
    }

    public static function photos(int $case): int
    {
        return TenantDB::table('repasse_case_evidence')->where('repasse_case_id', $case)
            ->where('document_type','foto_veiculo')->where('mime','like','image/%')->whereNull('archived_at')->count();
    }

    public static function check(?int $case = null): void
    {
        self::checkTenant(TenantContext::requireId(),$case);
    }

    // Only for server-derived tenant IDs from an authorized vehicle/grant.
    // Caller must hold the tenant lock (vehicle creation) or case lock (photos).
    public static function checkTenant(int $tenant, ?int $case=null):void
    {
        $plan = self::forTenant($tenant);
        $key = $case === null ? 'vehicle_limit' : 'photo_limit';
        $limit = $plan?->{$key};
        if ($limit === null) return;
        $used = $case === null ? DB::table('repasse_cases')->where('tenant_id',$tenant)->whereNull('admin_deleted_at')->where('status','draft')->whereNull('sold_on')->count()
            : DB::table('repasse_case_evidence')->where('tenant_id',$tenant)->where('repasse_case_id',$case)->where('document_type','foto_veiculo')->where('mime','like','image/%')->whereNull('archived_at')->count();
        if ($used >= $limit) {
            throw new HttpResponseException(response()->json([
                'message' => 'Limite do plano atingido.', 'code' => 'plan_limit_reached',
                'quota' => $key, 'limit' => $limit, 'used' => $used,
            ], 409));
        }
    }
}
