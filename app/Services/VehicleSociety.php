<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Allocation in cents/basis points, with deterministic largest remainder by user id. */
final class VehicleSociety
{
    public static function allocate(int $amount,array $weights):array
    {
        ksort($weights,SORT_NUMERIC);
        $sum=array_sum($weights); abort_unless($sum>0,422,'Pesos inválidos.');
        $negative=$amount<0; $amount=abs($amount); $out=[]; $remainders=[];
        // Bound intermediate products independently of the amount in cents.
        foreach($weights as $id=>$weight){
            $whole=intdiv($amount,$sum)*$weight;
            $fraction=($amount%$sum)*$weight;
            $out[$id]=$whole+intdiv($fraction,$sum);$remainders[$id]=$fraction%$sum;
        }
        uksort($remainders,fn($a,$b)=>($remainders[$b]<=>$remainders[$a])?:($a<=>$b));
        $left=$amount-array_sum($out);
        foreach(array_keys($remainders) as $id){if($left--<=0)break;$out[$id]++;}
        return $negative?array_map(fn($v)=>-$v,$out):$out;
    }
    public static function agreements(object $vehicle){return DB::table('vehicle_society_agreements')->where('tenant_id',$vehicle->tenant_id)->where('vehicle_id',$vehicle->id);}
    public static function members(object $agreement){return DB::table('vehicle_society_members')->where('tenant_id',$agreement->tenant_id)->where('agreement_id',$agreement->id);}
    public static function movements(object $vehicle){return DB::table('vehicle_society_movements')->where('tenant_id',$vehicle->tenant_id)->where('vehicle_id',$vehicle->id);}
    public static function recognizedResult(object $vehicle):?int
    {
        if($vehicle->sold_on===null||$vehicle->sale_amount_cents===null||$vehicle->purchase_amount_cents===null)return null;
        $totals=DB::table('repasse_case_financial_entries')->where('tenant_id',$vehicle->tenant_id)->where('repasse_case_id',$vehicle->id)->whereNull('voided_at')->where('status','realized')->selectRaw('kind, SUM(amount_cents) AS total')->groupBy('kind')->pluck('total','kind');
        return (int)$vehicle->sale_amount_cents+(int)($totals['income']??0)-(int)$vehicle->purchase_amount_cents-(int)($totals['expense']??0);
    }
    public static function assertMutable(int $tenant,int $case):void
    {
        if(DB::table('vehicle_society_closeouts')->where('tenant_id',$tenant)->where('vehicle_id',$case)->whereIn('state',['pending','confirmed','reopening'])->exists())
            throw ValidationException::withMessages(['society'=>'Cancele ou reabra o acerto societário com consentimento antes de alterar a operação.']);
    }
    public static function assertNoReimbursement(int $tenant,int $case,int $entry):void
    {
        if(DB::table('vehicle_society_movements')->where('tenant_id',$tenant)->where('vehicle_id',$case)->where('entry_id',$entry)->where('kind','reimbursement')->whereIn('state',['pending','confirmed'])->exists())
            throw ValidationException::withMessages(['entry'=>'Resolva o reembolso societário antes de retificar ou estornar o custo.']);
    }
}
