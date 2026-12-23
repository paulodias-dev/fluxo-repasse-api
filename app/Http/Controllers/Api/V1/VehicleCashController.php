<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\CaseOperations;
use App\Services\VehicleCashLedger;
use App\Services\VehicleFinanceWorkspace;
use App\Services\WorkspacePilot;
use App\Support\TenantContext;
use App\Support\TenantDB;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class VehicleCashController extends Controller
{
    public function __construct(private CaseOperations $operations, private VehicleCashLedger $ledger, private VehicleFinanceWorkspace $finance) {}

    private function period(Request $request): array
    {
        $data=$request->validate(['from'=>['sometimes','date_format:Y-m-d'],'to'=>['sometimes','date_format:Y-m-d'],'page'=>['sometimes','integer','min:1'],'entry_page'=>['sometimes','integer','min:1']]);
        $this->finance->rejectInvalidDateRange($data);
        return $data;
    }
    public function portfolio(Request $request): JsonResponse
    {
        $p=$this->period($request);
        return response()->json(['data'=>$this->ledger->overview(null,$p['from']??null,$p['to']??null),'payment_executed'=>false])->header('Cache-Control','no-store, private');
    }
    public function index(Request $request, int $case): JsonResponse
    {
        $vehicle=$this->operations->ensureExists($case);
        $p=$this->period($request);
        $rows=TenantDB::table('vehicle_cash_movements')->where('repasse_case_id',$case);
        if(isset($p['from'])) $rows->where('effective_on','>=',$p['from']);
        if(isset($p['to'])) $rows->where('effective_on','<=',$p['to']);
        $purchase=(int)VehicleCashLedger::movements($case,'purchase')->whereNull('reversed_at')->sum('amount_cents');
        $sale=(int)VehicleCashLedger::movements($case,'sale')->whereNull('reversed_at')->sum('amount_cents');
        $entries=TenantDB::table('repasse_case_financial_entries')->where('repasse_case_id',$case)->whereNull('voided_at')
            ->where('status','planned')->select('id','description','kind','amount_cents','effective_on')
            ->selectSub(TenantDB::table('vehicle_cash_movements as m')->whereColumn('m.entry_id','repasse_case_financial_entries.id')->whereNull('m.reversed_at')->selectRaw('COALESCE(SUM(m.amount_cents),0)'), 'paid_cents')->orderBy('id')->paginate(30, ['*'], 'entry_page');
        return response()->json(['data'=>['summary'=>$this->ledger->overview($case,$p['from']??null,$p['to']??null),
            'purchase_remaining_cents'=>$vehicle->purchase_amount_cents===null?null:max(0,(int)$vehicle->purchase_amount_cents-$purchase),
            'sale_remaining_cents'=>$vehicle->sold_on===null||$vehicle->sale_amount_cents===null?null:max(0,(int)$vehicle->sale_amount_cents-$sale),
            'entries'=>$entries,'movements'=>$rows->select('id','entry_id','source','kind','amount_cents','effective_on','created_by','counterparty_user_id','reversed_at','reversed_by','reverse_reason','created_at')->orderByDesc('id')->paginate(30)],'payment_executed'=>false])->header('Cache-Control','no-store, private');
    }

    /**
     * Concilia registros legados: valor e data informados no dossiê geram a
     * baixa declarativa integral quando ainda não existe baixa ativa.
     * Nenhum pagamento bancário é executado.
     */
    public function settleProfile(Request $request, int $case): JsonResponse
    {
        $this->operations->restrict($request, []);
        $actor=(int)$request->user('api')->id;
        $created=DB::transaction(function () use ($case, $actor, $request): array {
            WorkspacePilot::guardSecondaryWrite($request->user('api'));
            DB::table('tenants')->where('id', TenantContext::requireId())->lockForUpdate()->first();
            $vehicle=TenantDB::table('repasse_cases')->where('id',$case)->whereNull('admin_deleted_at')->lockForUpdate()->firstOrFail();
            \App\Services\VehicleSociety::assertMutable((int)$vehicle->tenant_id,$case);
            return $this->ledger->settleDeclaredProfile($case,$vehicle,$actor);
        },3);
        return response()->json([
            'data'=>['created'=>$created,'created_count'=>count($created)],
            'payment_executed'=>false,
        ],$created===[]?200:201)->header('Cache-Control','no-store, private');
    }

    public function simulate(Request $request, int $case): JsonResponse
    {
        $vehicle=$this->operations->ensureExists($case);
        $d=$request->validate(['sale_amount_cents'=>['required','integer','min:1','max:999999999999']]);
        $entries=TenantDB::table('repasse_case_financial_entries')->where('repasse_case_id',$case)->whereNull('voided_at')
            ->selectRaw('kind, SUM(amount_cents) AS total')->groupBy('kind')->pluck('total','kind');
        $cost=$vehicle->purchase_amount_cents===null?null:(int)$vehicle->purchase_amount_cents+(int)($entries['expense']??0);
        $income=(int)($entries['income']??0);
        $sale=(int)$d['sale_amount_cents'];
        $result=$cost===null?null:$sale+$income-$cost;
        return response()->json(['data'=>['simulated_sale_cents'=>$sale,'projected_cost_cents'=>$cost,
            'projected_operational_income_cents'=>$income,'break_even_sale_cents'=>$cost===null?null:max(0,$cost-$income),
            'projected_result_cents'=>$result,'projected_roi_bps'=>$cost===null||$cost<=0?null:(int)round($result/$cost*10000),
            'projected_margin_bps'=>$result===null?null:(int)round($result/$sale*10000),'simulation_only'=>true]],200)->header('Cache-Control','no-store, private');
    }

    public function store(Request $request,int $case): JsonResponse
    {
        $this->operations->restrict($request,['source','entry_id','amount_cents','effective_on','request_key','counterparty_user_id']);
        $data=$request->validate(['source'=>['required',Rule::in(['entry','purchase','sale'])],
            'entry_id'=>['required_if:source,entry','prohibited_unless:source,entry','integer','min:1'],
            'amount_cents'=>['required','integer','min:1','max:999999999999'],
            'effective_on'=>['required','date_format:Y-m-d','before_or_equal:today'],'request_key'=>['required','uuid'],
            'counterparty_user_id'=>['sometimes','nullable','integer','min:1']]);
        $actor=(int)$request->user('api')->id;
        $entry=isset($data['entry_id'])?(int)$data['entry_id']:null;
        $digest=hash('sha256',json_encode([$case,$actor,$data['source'],$entry,(int)$data['amount_cents'],$data['effective_on'],isset($data['counterparty_user_id'])?(int)$data['counterparty_user_id']:null],JSON_THROW_ON_ERROR));
        $result=DB::transaction(function () use($request,$case,$data,$actor,$entry,$digest):array {
            WorkspacePilot::guardSecondaryWrite($request->user('api'));
            DB::table('tenants')->where('id',TenantContext::requireId())->lockForUpdate()->first();
            $vehicle=TenantDB::table('repasse_cases')->where('id',$case)->lockForUpdate()->firstOrFail();
            $previous=TenantDB::table('vehicle_cash_movements')->where('request_key',$data['request_key'])->first();
            if($previous){abort_unless(hash_equals($previous->intent_sha256,$digest),409,'Chave usada em outra operação.');return [(int)$previous->id,false];}
            \App\Services\VehicleSociety::assertMutable(TenantContext::requireId(),$case);
            $counterparty=isset($data['counterparty_user_id'])?(int)$data['counterparty_user_id']:null;
            if($counterparty!==null){
                $tenant=TenantContext::requireId();
                $allowed=WorkspacePilot::enabled()?WorkspacePilot::activeMember($tenant,$counterparty):TenantDB::table('users')->where('id',$counterparty)->where('is_active',true)->whereNull('privacy_closed_at')->exists();
                abort_unless($allowed,422,'Pagador ou recebedor não autorizado neste espaço.');
            }
            $source=$data['source']; $kind=$source==='sale'?'income':'expense'; $due=null; $record=null;
            $history=VehicleCashLedger::movements($case,$source,$entry);
            if($source==='entry'){
                $record=TenantDB::table('repasse_case_financial_entries')->where('repasse_case_id',$case)->where('id',$entry)->lockForUpdate()->firstOrFail();
                abort_unless($record->voided_at===null && $record->status==='planned',422,'Somente compromisso previsto ativo aceita baixa.');
                $limit=(int)$record->amount_cents; $kind=$record->kind; $due=$record->effective_on;
                // Fuel records already represent full declared expenses; never duplicate them.
                abort_if(TenantDB::table('repasse_case_fuel_records')->where('financial_entry_id',$entry)->exists(),422);
            }else{
                $limit=$source==='sale'?($vehicle->sold_on===null?null:$vehicle->sale_amount_cents):$vehicle->purchase_amount_cents;
                abort_if($limit===null,422,'Registre o valor de compra ou a venda realizada antes da baixa.');
            }
            $paid=(int)(clone $history)->whereNull('reversed_at')->sum('amount_cents');
            abort_if($paid+(int)$data['amount_cents']>(int)$limit,422,'Valor excede o saldo pendente.');
            $id=TenantDB::table('vehicle_cash_movements')->insertGetId([
                'repasse_case_id'=>$case,'entry_id'=>$entry,'source'=>$source,'kind'=>$kind,'amount_cents'=>(int)$data['amount_cents'],
                'effective_on'=>$data['effective_on'],'original_due_on'=>$due,'request_key'=>$data['request_key'],'intent_sha256'=>$digest,
                'created_by'=>$actor,'counterparty_user_id'=>$counterparty,'created_at'=>now(),'updated_at'=>now(),
            ]);
            if($record){
                if($paid+(int)$data['amount_cents']===$limit){
                    $lastDate=(clone $history)->whereNull('reversed_at')->max('effective_on');
                    $payers=(clone $history)->whereNull('reversed_at')->distinct()->pluck('counterparty_user_id');
                    $payer=$payers->count()===1?$payers->first():null;
                    TenantDB::table('repasse_case_financial_entries')->where('id',$entry)->update(['status'=>'realized','effective_on'=>$lastDate,'paid_by_user_id'=>$payer,'updated_at'=>now()]);
                }
                $this->finance->event($case,$entry,$request,'cash_recorded',['movement_id'=>$id,'amount_cents'=>(int)$data['amount_cents']]);
            }
            $this->operations->event($case,$request,'vehicle_cash_recorded');
            return [$id,true];
        },3);
        return response()->json(['data'=>['id'=>$result[0]],'created'=>$result[1],'payment_executed'=>false],$result[1]?201:200)->header('Cache-Control','no-store, private');
    }
    public function reverse(Request $request,int $case,int $movement): JsonResponse
    {
        $this->operations->restrict($request,['reason']);
        $d=$request->validate(['reason'=>['required','string','min:5','max:500']]);
        $reason=trim($d['reason']); if(mb_strlen($reason)<5) throw ValidationException::withMessages(['reason'=>'Justifique o estorno.']);
        DB::transaction(function () use($request,$case,$movement,$reason):void {
            WorkspacePilot::guardSecondaryWrite($request->user('api'));
            DB::table('tenants')->where('id',TenantContext::requireId())->lockForUpdate()->first();
            TenantDB::table('repasse_cases')->where('id',$case)->lockForUpdate()->firstOrFail();
            $row=TenantDB::table('vehicle_cash_movements')->where('repasse_case_id',$case)->where('id',$movement)->lockForUpdate()->firstOrFail();
            if($row->reversed_at!==null){abort_unless($row->reverse_reason===$reason,409);return;}
            \App\Services\VehicleSociety::assertMutable(TenantContext::requireId(),$case);
            if($row->entry_id!==null) \App\Services\VehicleSociety::assertNoReimbursement(TenantContext::requireId(),$case,(int)$row->entry_id);
            TenantDB::table('vehicle_cash_movements')->where('id',$movement)->update(['reversed_at'=>now(),'reversed_by'=>$request->user('api')->id,'reverse_reason'=>$reason,'updated_at'=>now()]);
            if($row->entry_id!==null){
                $entry=TenantDB::table('repasse_case_financial_entries')->where('repasse_case_id',$case)->where('id',$row->entry_id)->lockForUpdate()->firstOrFail();
                if($entry->status==='realized' && $entry->voided_at===null) TenantDB::table('repasse_case_financial_entries')->where('id',$entry->id)->update(['status'=>'planned','effective_on'=>$row->original_due_on,'paid_by_user_id'=>null,'updated_at'=>now()]);
                $this->finance->event($case,(int)$entry->id,$request,'cash_reversed',['movement_id'=>$movement,'reason'=>$reason]);
            }
            $this->operations->event($case,$request,'vehicle_cash_reversed');
        },3);
        return response()->json(['payment_executed'=>false])->header('Cache-Control','no-store, private');
    }
}
