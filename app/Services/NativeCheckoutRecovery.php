<?php

namespace App\Services;

use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class NativeCheckoutRecovery
{
    public static function accountHash(string $account): string {
        return hash('sha256',strtolower($account));
    }
    private static function fingerprint(object $tenant): ?string {
        if (!$tenant->store_account_token || !$tenant->store_checkout_snapshot) return null;
        return hash('sha256',self::accountHash($tenant->store_account_token).':'.$tenant->store_checkout_snapshot);
    }
    public static function pending(object $tenant): ?object {
        $key=self::fingerprint($tenant);
        if (!$key) return null;
        return DB::table('native_checkout_recoveries')->where('tenant_id',$tenant->id)
            ->where('fingerprint',$key)->where('status','requested')->first();
    }
    private static function safe(?object $case): ?array {
        return $case ? ['id'=>$case->id,'status'=>$case->status,'channel'=>$case->channel,'created_at'=>$case->created_at] : null;
    }
    public static function current(int $tenant): ?array {
        if (!NativeStoreBilling::enabled()) return null;
        $row=DB::table('tenants')->where('id',$tenant)->firstOrFail();
        return self::safe(self::pending($row));
    }
    public static function request(Request $request): array {
        abort_unless(NativeStoreBilling::enabled(),503);
        return DB::transaction(function () use ($request) {
            $actor=WorkspaceBillingAuthority::lock($request);
            $tenant=TenantContext::requireId();
            $row=DB::table('tenants')->where('id',$tenant)->lockForUpdate()->firstOrFail();
            $snapshot=NativeStoreBilling::checkoutSnapshot($row);
            abort_unless($snapshot && self::fingerprint($row),409,'Não existe intenção recuperável.');
            abort_if(NativeStoreBilling::reservationActive($tenant),409,'A reserva ainda está vigente.');
            $old=self::pending($row);
            if ($old) return self::safe($old);
            $id=(string)Str::uuid();
            DB::table('native_checkout_recoveries')->insert([
                'id'=>$id,'tenant_id'=>$tenant,'fingerprint'=>self::fingerprint($row),
                'account_hash'=>self::accountHash($row->store_account_token),'channel'=>$snapshot['channel'],
                'product_id'=>$snapshot['product_id'],'base_plan'=>$snapshot['base_plan'],'plan_id'=>$snapshot['plan_id'],
                'period'=>$snapshot['period'],'snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR),
                'status'=>'requested','requested_by'=>$actor->id,'created_at'=>now(),'updated_at'=>now(),
            ]);
            BillingAudit::record($request,'native_recovery_requested','native_recovery',$id,null,['status'=>'requested'],'Solicitação de recuperação sandbox sem comprovante.');
            return self::safe(DB::table('native_checkout_recoveries')->where('id',$id)->firstOrFail());
        },3);
    }
    public static function archive(Request $request,string $id,string $reason): array {
        abort_unless(NativeStoreBilling::enabled(),503);
        return DB::transaction(function () use ($request,$id,$reason) {
            $initial=DB::table('native_checkout_recoveries')->where('id',$id)->firstOrFail();
            // Same lock order as prepare and verify: tenant first, then dependent rows.
            $row=DB::table('tenants')->where('id',$initial->tenant_id)->lockForUpdate()->firstOrFail();
            $case=DB::table('native_checkout_recoveries')->where('id',$id)->lockForUpdate()->firstOrFail();
            if ($case->status==='archived') return self::safe($case);
            abort_unless($case->status==='requested' && self::fingerprint($row)===$case->fingerprint,409,'Intenção alterada ou já conciliada.');
            abort_if(NativeStoreBilling::reservationActive((int)$row->id),409,'Existe reserva vigente.');
            // An unrelated existing contract still blocks future checkout through hasOpen/webConflict.
            // Archiving only this intent must not deadlock an older late receipt in conflict.
            // A lack of receipt is NOT a provider confirmation. Keep the original snapshot and
            // old account binding permanently; rotate the token so a late receipt cannot consume a new intent.
            DB::table('native_checkout_recoveries')->where('id',$id)->update(['status'=>'archived','resolved_by'=>$request->user('api')->id,'resolved_at'=>now(),'updated_at'=>now()]);
            DB::table('tenants')->where('id',$row->id)->update(['store_account_token'=>null,'store_checkout_until'=>null,'store_checkout_channel'=>null,'store_checkout_snapshot'=>null]);
            BillingAudit::record($request,'native_recovery_archived','native_recovery',$id,['status'=>'requested'],['status'=>'archived'],$reason);
            return self::safe(DB::table('native_checkout_recoveries')->where('id',$id)->firstOrFail());
        },3);
    }
    public static function archived(int $tenant,string $account): ?object {
        return DB::table('native_checkout_recoveries')->where('tenant_id',$tenant)->where('account_hash',self::accountHash($account))->where('status','archived')->first();
    }
    public static function markReconciled(object $tenant): void {
        $case=self::pending($tenant);
        if ($case) DB::table('native_checkout_recoveries')->where('id',$case->id)->where('status','requested')->update(['status'=>'reconciled','resolved_at'=>now(),'updated_at'=>now()]);
    }
}
