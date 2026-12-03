<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;

final class SocietyCloseout {
    public static function rows(object $v){return DB::table('vehicle_society_closeouts')->where('tenant_id',$v->tenant_id)->where('vehicle_id',$v->id);}
    public static function members(object $row){return DB::table('vehicle_society_closeout_members')->where('tenant_id',$row->tenant_id)->where('closeout_id',$row->id);}
    public static function snapshot(object $v):array {
        $a=VehicleSociety::agreements($v)->where('state','active')->firstOrFail();
        abort_if(VehicleSociety::agreements($v)->where('state','pending')->exists(),422,'Resolva a proposta de acordo pendente.');
        $result=VehicleSociety::recognizedResult($v);
        abort_if($result===null||$v->status!=='archived',422,'Conclua a venda e informe o valor de compra.');
        $cash=DB::table('vehicle_cash_movements')->where('tenant_id',$v->tenant_id)->where('repasse_case_id',$v->id)->whereNull('reversed_at');
        abort_unless((int)(clone $cash)->where('source','purchase')->sum('amount_cents')===(int)$v->purchase_amount_cents && (int)(clone $cash)->where('source','sale')->sum('amount_cents')===(int)$v->sale_amount_cents,422,'Registre integralmente pagamento da compra e recebimento da venda.');
        $entries=DB::table('repasse_case_financial_entries')->where('tenant_id',$v->tenant_id)->where('repasse_case_id',$v->id)->whereNull('voided_at');
        abort_if((clone $entries)->where('status','!=','realized')->exists(),422,'Resolva os compromissos previstos.');
        abort_if(VehicleSociety::movements($v)->where(function($q){$q->where('state','pending')->orWhere(fn($r)=>$r->where('state','confirmed')->whereNotNull('reversal_requested_by'));})->exists(),422,'Resolva declarações e estornos pendentes.');
        $shares=VehicleSociety::members($a)->where('decision','accepted')->orderBy('user_id')->pluck('share_bps','user_id')->map(fn($x)=>(int)$x)->all();
        abort_unless(count($shares)>=2 && array_sum($shares)===10000,422,'Acordo inválido.');
        $alloc=VehicleSociety::allocate($result,$shares);$lines=[];
        foreach($shares as $id=>$bps){
            $totals=VehicleSociety::movements($v)->where('member_id',$id)->where('state','confirmed')->selectRaw('kind,SUM(amount_cents) as total')->groupBy('kind')->pluck('total','kind');
            $capital=(int)($totals['contribution']??0)-(int)($totals['capital_return']??0);
            $unreimbursed=(int)(clone $entries)->where('kind','expense')->where('paid_by_user_id',$id)->sum('amount_cents')-(int)($totals['reimbursement']??0);
            abort_if($capital<0||$unreimbursed<0,422,'Saldo societário inconsistente.');
            $lines[]=['user_id'=>(int)$id,'share_bps'=>$bps,'capital_balance_cents'=>$capital,'unreimbursed_cents'=>$unreimbursed,'result_share_cents'=>$alloc[$id],'net_cents'=>$capital+$unreimbursed+$alloc[$id]];
        }
        return ['agreement_id'=>(int)$a->id,'vehicle_id'=>(int)$v->id,'purchase_cents'=>(int)$v->purchase_amount_cents,'sale_cents'=>(int)$v->sale_amount_cents,'result_cents'=>$result,'lines'=>$lines];
    }
    public static function hash(array $snapshot):string{return hash('sha256',json_encode($snapshot,JSON_THROW_ON_ERROR));}
    private static function visibleQuery(object $v,int $user,bool $owner) {
        $q=self::rows($v);if(!$owner)$q->whereExists(function($q)use($v,$user){$q->selectRaw('1')->from('vehicle_society_closeout_members as m')->where('m.tenant_id',$v->tenant_id)->where('m.user_id',$user)->whereColumn('m.closeout_id','vehicle_society_closeouts.id');});
        return $q;
    }
    public static function visible(object $v,int $user,bool $owner):?array {
        $row=self::visibleQuery($v,$user,$owner)->orderByDesc('id')->first();
        return $row?self::format($row,$user,$owner):null;
    }
    public static function history(object $v,int $user,bool $owner) {
        return self::visibleQuery($v,$user,$owner)->whereIn('state',['declined','cancelled','reversed'])->orderByDesc('id')->paginate(15,['*'],'closeout_page')->through(fn($row)=>self::format($row,$user,$owner));
    }
    private static function format(object $row,int $user,bool $owner):array {
        $snapshot=json_decode($row->snapshot_json,true,512,JSON_THROW_ON_ERROR);
        $lines=$owner?$snapshot['lines']:array_values(array_filter($snapshot['lines'],fn($l)=>(int)$l['user_id']===$user));
        $members=self::members($row)->select('user_id','decision','decided_at','reopen_accepted_at');if(!$owner)$members->where('user_id',$user);
        return ['id'=>(int)$row->id,'state'=>$row->state,'reason'=>$row->reason,'reopen_reason'=>$row->reopen_reason,'snapshot_sha256'=>$row->snapshot_sha256,'lines'=>$lines,'members'=>$members->get(),'confirmed_at'=>$row->confirmed_at,'reversed_at'=>$row->reversed_at];
    }
}
