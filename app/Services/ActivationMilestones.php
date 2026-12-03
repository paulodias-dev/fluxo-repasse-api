<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Backend-only milestones, one row per space and event, no payloads, PII or money. */
final class ActivationMilestones
{
    public const EVENTS=['vehicle_created','expense_created','checkout_created','payment_verified'];
    public static function record(int $tenant,string $event):void
    {
        if(!in_array($event,self::EVENTS,true))throw new \InvalidArgumentException('Evento de ativação desconhecido.');
        // Keep demo data and all sandbox charges outside production metrics.
        if(!app()->environment('production'))return;
        DB::table('activation_milestones')->insertOrIgnore(['tenant_id'=>$tenant,'event'=>$event,'occurred_at'=>now()]);
    }

    public static function progress(int $tenant):array
    {
        $vehicle=DB::table('repasse_cases')->where('tenant_id',$tenant)->whereNull('admin_deleted_at')->exists();
        $expense=DB::table('repasse_case_financial_entries as e')->join('repasse_cases as v',fn($j)=>$j->on('v.id','=','e.repasse_case_id')->on('v.tenant_id','=','e.tenant_id'))
            ->where('e.tenant_id',$tenant)->where('e.kind','expense')->whereNull('e.voided_at')->whereNull('v.admin_deleted_at')->exists();
        $checkout=DB::table('saas_subscriptions')->where('tenant_id',$tenant)->where('environment','production')->exists();
        $payment=DB::table('saas_charges')->where('tenant_id',$tenant)->where('environment','production')->where('status','approved')->where('refunded_cents',0)->whereNotNull('paid_until')->exists();
        $first=DB::table('activation_milestones')->where('tenant_id',$tenant)->pluck('occurred_at','event');
        return ['vehicle_recorded'=>$vehicle,'expense_recorded'=>$expense,'checkout_created'=>$checkout,'payment_verified'=>$payment,'first_observed'=>$first,'next_action'=>!$vehicle?'vehicle':(!$expense?'expense':'complete'),'payment_is_entitlement'=>false];
    }
}
