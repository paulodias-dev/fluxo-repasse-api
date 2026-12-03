<?php
namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\CollaborationAccess;
use App\Services\VehicleSociety as Society;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class VehicleSocietyController extends Controller
{
    public function __construct(private readonly CollaborationAccess $access){}
    private function reply(array $data,int $code=200):JsonResponse{return response()->json(['data'=>$data,'payment_executed'=>false],$code)->header('Cache-Control','no-store, private');}
    private function actor(Request $r):object{$u=$this->access->actor($r);abort_unless($u->email_verified_at!==null,403,'Confirme seu e-mail.');return $u;}
    private function vehicle(int $id,bool $lock=false):object{
        $q=DB::table('repasse_cases')->where('id',$id)->whereNull('admin_deleted_at');return ($lock?$q->lockForUpdate():$q)->firstOrFail();
    }
    private function owner(object $u,object $v):bool{return (int)$v->tenant_id===TenantContext::requireId()&&(int)$v->created_by===(int)$u->id&&$u->hasPermission('cases.manage');}
    private function member(object $u,object $v):bool{
        return DB::table('vehicle_society_members as m')->join('vehicle_society_agreements as a',function($j){$j->on('a.id','=','m.agreement_id')->on('a.tenant_id','=','m.tenant_id');})
            ->where('a.vehicle_id',$v->id)->where('a.tenant_id',$v->tenant_id)->where('m.user_id',$u->id)
            ->whereIn('a.state',['pending','active','superseded','declined','cancelled'])->exists();
    }
    private function eligible(object $v,int $id):bool{
        if($id===(int)$v->created_by)return true;
        $grant=DB::table('vehicle_access_grants as g')->join('users as u','u.id','=','g.recipient_id')->where('g.owner_tenant_id',$v->tenant_id)->where('g.vehicle_id',$v->id)->where('g.recipient_id',$id)->where('g.status','active')->whereNull('g.revoked_at')->where('g.include_history',true)->where('u.is_active',true)->whereNull('u.privacy_closed_at')->whereNotNull('u.email_verified_at')->select('g.*')->first();
        return $grant && \App\Services\VehicleGrantScopes::valid($grant) && \App\Services\VehicleGrantScopes::allows($grant,'finance_read');
    }
    public function directory(Request $r):JsonResponse{
        $r->validate(['page'=>['sometimes','integer','min:1']]);
        $u=$this->actor($r);
        $rows=DB::table('vehicle_society_members as m')->join('vehicle_society_agreements as a',function($j){$j->on('a.id','=','m.agreement_id')->on('a.tenant_id','=','m.tenant_id');})
            ->join('repasse_cases as v',function($j){$j->on('v.id','=','a.vehicle_id')->on('v.tenant_id','=','a.tenant_id');})
            ->where('m.user_id',$u->id)->whereNull('v.admin_deleted_at')->whereIn('a.state',['pending','active','superseded','declined','cancelled'])
            ->select('v.id','v.title')->distinct()->orderByDesc('v.id')->paginate(30);
        return $this->reply($rows->toArray());
    }
    public function show(Request $r,int $vehicle):JsonResponse{
        $r->validate(['page'=>['sometimes','integer','min:1'],'history_page'=>['sometimes','integer','min:1'],'closeout_page'=>['sometimes','integer','min:1']]);
        $u=$this->actor($r);$v=$this->vehicle($vehicle);$owner=$this->owner($u,$v);abort_unless($owner||$this->member($u,$v),404);
        $active=Society::agreements($v)->where('state','active')->first();
        $pending=Society::agreements($v)->where('state','pending')->first();
        $format=function($a)use($u,$owner){
            if(!$a||(!$owner&&!Society::members($a)->where('user_id',$u->id)->exists()))return null;
            return ['id'=>(int)$a->id,'version'=>(int)$a->version,'state'=>$a->state,'mode'=>$a->mode,
                'members'=>Society::members($a)->orderBy('user_id')->get(['user_id','share_bps','agreed_capital_cents','decision','decided_at'])];
        };
        $eligible=$owner?DB::table('vehicle_access_grants as g')->join('users as u','u.id','=','g.recipient_id')->where('g.owner_tenant_id',$v->tenant_id)->where('g.vehicle_id',$v->id)->where('g.status','active')->whereNull('g.revoked_at')->where('g.include_history',true)->where('u.is_active',true)->whereNull('u.privacy_closed_at')->whereNotNull('u.email_verified_at')->get(['u.id','u.name','g.allow_write','g.scope_json'])->filter(fn($g)=>\App\Services\VehicleGrantScopes::valid($g)&&\App\Services\VehicleGrantScopes::allows($g,'finance_read'))->map(fn($g)=>['id'=>$g->id,'name'=>$g->name])->values():[];
        $result=$active?Society::recognizedResult($v):null;
        $activeMember=$active&&Society::members($active)->where('user_id',$u->id)->exists();
        $members=$active?Society::members($active)->pluck('share_bps','user_id')->map(fn($v)=>(int)$v)->all():[];
        $alloc=$result===null?[]:Society::allocate($result,$members);
        $mov=Society::movements($v);if(!$owner){$mov->where('member_id',$u->id);if(!$activeMember)$mov->whereRaw('1 = 0');}
        $balances=[];foreach($members as $id=>$bps){if(!$owner&&(int)$id!==(int)$u->id)continue;
            $confirmed=Society::movements($v)->where('member_id',$id)->where('state','confirmed')->selectRaw('kind, SUM(amount_cents) AS total')->groupBy('kind')->pluck('total','kind');
            $costs=DB::table('repasse_case_financial_entries')->where('tenant_id',$v->tenant_id)->where('repasse_case_id',$v->id)->where('paid_by_user_id',$id)->where('kind','expense')->where('status','realized')->whereNull('voided_at')->sum('amount_cents');
            $balances[]=['user_id'=>(int)$id,'contributed_cents'=>(int)($confirmed['contribution']??0),'capital_returned_cents'=>(int)($confirmed['capital_return']??0),'capital_balance_cents'=>(int)($confirmed['contribution']??0)-(int)($confirmed['capital_return']??0),'costs_paid_cents'=>(int)$costs,'reimbursed_cents'=>(int)($confirmed['reimbursement']??0),'result_share_cents'=>$alloc[$id]??null];
        }
        $history=Society::agreements($v)->whereIn('state',['superseded','declined','cancelled']);
        if(!$owner)$history->whereExists(function($q)use($u,$v){$q->selectRaw('1')->from('vehicle_society_members as m')->where('m.tenant_id',$v->tenant_id)->where('m.user_id',$u->id)->whereColumn('m.agreement_id','vehicle_society_agreements.id');});
        $versions=$history->orderByDesc('version')->paginate(20,['*'],'history_page')->through($format);
        $movementPage=$mov->select('id','agreement_id','member_id','created_by','entry_id','kind','amount_cents','effective_on','state','reason','reversal_requested_by','reversal_reason','reversed_at')->orderByDesc('id')->paginate(30);
        $events=DB::table('vehicle_society_resolution_events')->where('tenant_id',$v->tenant_id)->where('vehicle_id',$v->id)->whereIn('movement_id',$movementPage->getCollection()->pluck('id'))->orderByDesc('id')->get(['id','movement_id','actor_id','event','reason','created_at'])->groupBy('movement_id');
        $movementPage->through(function($m)use($events){$m->resolution_events=$events->get($m->id,collect())->values();return $m;});
        return $this->reply(['history'=>$versions,'vehicle_id'=>(int)$v->id,'title'=>$v->title,'owner'=>$owner,'actor_id'=>(int)$u->id,'eligible'=>$eligible,'active'=>$format($active),'pending'=>$format($pending),'balances'=>$balances,
            'movements'=>$movementPage,
            'closeout'=>\App\Services\SocietyCloseout::visible($v,(int)$u->id,$owner),
            'closeout_history'=>\App\Services\SocietyCloseout::history($v,(int)$u->id,$owner),
            'result_is_cash'=>false]);
    }
    public function costs(Request $r,int $vehicle):JsonResponse{
        $u=$this->actor($r);$v=$this->vehicle($vehicle);abort_unless($this->owner($u,$v),404);
        $d=$r->validate(['member_id'=>['required','integer','min:1'],'page'=>['sometimes','integer','min:1']]);
        $a=Society::agreements($v)->where('state','active')->firstOrFail();
        abort_unless(Society::members($a)->where('user_id',$d['member_id'])->exists(),404);
        $used=Society::movements($v)->where('kind','reimbursement')->where('state','confirmed')->where('member_id',$d['member_id'])->select('entry_id')->selectRaw('SUM(amount_cents) AS reimbursed')->groupBy('entry_id');
        $q=DB::table('repasse_case_financial_entries as e')->leftJoinSub($used,'used',fn($j)=>$j->on('used.entry_id','=','e.id'))
            ->where('e.tenant_id',$v->tenant_id)->where('e.repasse_case_id',$vehicle)->where('e.paid_by_user_id',$d['member_id'])->where('e.kind','expense')->where('e.status','realized')->whereNull('e.voided_at')
            ->whereRaw('e.amount_cents > COALESCE(used.reimbursed,0)')->select('e.id','e.description','e.effective_on','e.amount_cents')->selectRaw('e.amount_cents - COALESCE(used.reimbursed,0) AS remaining_cents');
        return $this->reply($q->orderByDesc('e.id')->paginate(30)->toArray());
    }
    public function propose(Request $r,int $vehicle):JsonResponse{
        $u=$this->actor($r);$d=$r->validate(['mode'=>['required',Rule::in(['equal','capital','custom'])],'request_key'=>['required','uuid'],'members'=>['required','array','min:2','max:20'],'members.*.user_id'=>['required','integer','distinct'],'members.*.share_bps'=>['nullable','integer','min:1','max:10000'],'members.*.agreed_capital_cents'=>['nullable','integer','min:1','max:10000000']]);
        $id=DB::transaction(function()use($u,$d,$vehicle){
            $v=$this->vehicle($vehicle);abort_unless($this->owner($u,$v),404);
            DB::table('tenants')->where('id',$v->tenant_id)->lockForUpdate()->firstOrFail();
            $v=$this->vehicle($vehicle,true);abort_unless($this->owner($u,$v),404);
            $rows=collect($d['members'])->map(fn($row)=>['user_id'=>(int)$row['user_id'],'share_bps'=>isset($row['share_bps'])?(int)$row['share_bps']:null,'agreed_capital_cents'=>isset($row['agreed_capital_cents'])?(int)$row['agreed_capital_cents']:null])->sortBy('user_id')->values()->all();$hash=hash('sha256',json_encode([$vehicle,$d['mode'],$rows],JSON_THROW_ON_ERROR));
            $old=DB::table('vehicle_society_agreements')->where('tenant_id',$v->tenant_id)->where('request_key',$d['request_key'])->first();
            if($old){abort_unless(hash_equals($old->intent_sha256,$hash),409);return (int)$old->id;}
            Society::assertMutable((int)$v->tenant_id,$vehicle);
            abort_unless($v->status==='draft',422);
            abort_if(Society::agreements($v)->where('state','pending')->exists(),409,'Existe acordo aguardando aceite.');
            abort_if(DB::table('repasse_case_partnerships')->where('tenant_id',$v->tenant_id)->where('repasse_case_id',$vehicle)->exists(),422,'Regularize a parceria legada antes de ativar sociedade.');
            $ids=array_map(fn($x)=>(int)$x['user_id'],$rows);abort_unless(in_array((int)$u->id,$ids,true),422,'Inclua o titular.');
            $active=Society::agreements($v)->where('state','active')->first();
            if($active){$previous=Society::members($active)->pluck('user_id')->map(fn($x)=>(int)$x)->all();abort_if(array_diff($previous,$ids),422,'A saída de sócio exige acerto próprio; não remova direitos por revisão.');}
            else $previous=[];
            $weights=[];foreach($rows as $row){$id=(int)$row['user_id'];abort_unless(in_array($id,$previous,true)||$this->eligible($v,$id),422,'Sócio novo exige compartilhamento com histórico aceito.');
                $weights[$id]=match($d['mode']){'equal'=>1,'capital'=>(int)($row['agreed_capital_cents']??0),default=>(int)($row['share_bps']??0)};abort_unless($weights[$id]>0,422);}
            if($d['mode']==='custom')abort_unless(array_sum($weights)===10000,422,'Percentuais devem somar 100%.');
            $shares=Society::allocate(10000,$weights);abort_if(min($shares)<1,422,'Participação mínima de 0,01%.');
            $version=1+(int)Society::agreements($v)->max('version');
            $id=DB::table('vehicle_society_agreements')->insertGetId(['tenant_id'=>$v->tenant_id,'vehicle_id'=>$vehicle,'version'=>$version,'state'=>'pending','mode'=>$d['mode'],'created_by'=>$u->id,'request_key'=>$d['request_key'],'intent_sha256'=>$hash,'created_at'=>now(),'updated_at'=>now()]);
            foreach($rows as $row){$member=(int)$row['user_id'];DB::table('vehicle_society_members')->insert(['tenant_id'=>$v->tenant_id,'agreement_id'=>$id,'user_id'=>$member,'share_bps'=>$shares[$member],'agreed_capital_cents'=>$row['agreed_capital_cents']??null,'decision'=>$member===(int)$u->id?'accepted':'pending','decided_at'=>$member===(int)$u->id?now():null]);if($member!==(int)$u->id)$this->access->notify($member,'society_agreement',['vehicle_id'=>$vehicle,'agreement_id'=>$id]);}
            return $id;
        },3);
        return $this->reply(['agreement_id'=>$id],201);
    }
    public function respond(Request $r,int $vehicle,int $agreement):JsonResponse{
        $u=$this->actor($r);$d=$r->validate(['accept'=>['required','boolean']]);
        DB::transaction(function()use($u,$d,$vehicle,$agreement){
            $v=$this->vehicle($vehicle,true);$a=Society::agreements($v)->where('id',$agreement)->lockForUpdate()->firstOrFail();
            $m=Society::members($a)->where('user_id',$u->id)->lockForUpdate()->firstOrFail();
            abort_unless($a->state==='pending',409);
            if(!$d['accept']&&$this->owner($u,$v)){Society::agreements($v)->where('id',$agreement)->update(['state'=>'cancelled','updated_at'=>now()]);return;}
            abort_unless($m->decision==='pending',409);
            Society::members($a)->where('id',$m->id)->update(['decision'=>$d['accept']?'accepted':'declined','decided_at'=>now()]);
            if(!$d['accept']){Society::agreements($v)->where('id',$agreement)->update(['state'=>'declined','updated_at'=>now()]);return;}
            if(Society::members($a)->where('decision','!=','accepted')->exists())return;
            $old=Society::agreements($v)->where('state','active')->first();
            $previous=$old?Society::members($old)->pluck('user_id')->map(fn($x)=>(int)$x)->all():[];
            foreach(Society::members($a)->pluck('user_id') as $id)abort_unless(in_array((int)$id,$previous,true)||$this->eligible($v,(int)$id),409,'Participante novo perdeu a autorização.');
            abort_unless($v->status==='draft',409);
            Society::agreements($v)->where('state','active')->update(['state'=>'superseded','updated_at'=>now()]);
            Society::agreements($v)->where('id',$agreement)->update(['state'=>'active','updated_at'=>now()]);
            $this->access->notify((int)$v->created_by,'society_activated',['vehicle_id'=>$vehicle,'agreement_id'=>$agreement]);
        },3);return $this->reply(['accepted'=>$d['accept']]);
    }
    public function record(Request $r,int $vehicle):JsonResponse{
        $u=$this->actor($r);$d=$r->validate(['member_id'=>['required','integer'],'kind'=>['required',Rule::in(['contribution','capital_return','reimbursement'])],'entry_id'=>['required_if:kind,reimbursement','prohibited_unless:kind,reimbursement','integer'],'amount_cents'=>['required','integer','min:1','max:999999999999'],'effective_on'=>['required','date_format:Y-m-d','before_or_equal:today'],'reason'=>['required','string','min:5','max:500'],'request_key'=>['required','uuid']]);
        $id=DB::transaction(function()use($u,$d,$vehicle){
            $v=$this->vehicle($vehicle);abort_unless($this->owner($u,$v),404);DB::table('tenants')->where('id',$v->tenant_id)->lockForUpdate()->firstOrFail();
            $v=$this->vehicle($vehicle,true);abort_unless($this->owner($u,$v),404);
            $a=Society::agreements($v)->where('state','active')->firstOrFail();$member=(int)$d['member_id'];
            abort_unless(Society::members($a)->where('user_id',$member)->exists(),422);
            $hash=hash('sha256',json_encode([$vehicle,$member,$d['kind'],(int)$d['amount_cents'],$d['effective_on'],trim($d['reason']),$d['entry_id']??null],JSON_THROW_ON_ERROR));
            $old=DB::table('vehicle_society_movements')->where('tenant_id',$v->tenant_id)->where('request_key',$d['request_key'])->first();if($old){abort_unless(hash_equals($old->intent_sha256,$hash),409);return (int)$old->id;}
            Society::assertMutable((int)$v->tenant_id,$vehicle);
            abort_unless(mb_strlen(trim($d['reason']))>=5,422);
            $row=['tenant_id'=>$v->tenant_id,'vehicle_id'=>$vehicle,'agreement_id'=>$a->id,'member_id'=>$member,'created_by'=>$u->id,'entry_id'=>$d['entry_id']??null,'kind'=>$d['kind'],'amount_cents'=>(int)$d['amount_cents'],'effective_on'=>$d['effective_on'],'reason'=>trim($d['reason']),'request_key'=>$d['request_key'],'intent_sha256'=>$hash,'state'=>'pending','created_at'=>now(),'updated_at'=>now()];
            $this->validateMovement($v,(object)$row);
            $id=DB::table('vehicle_society_movements')->insertGetId($row);
            if($member===(int)$u->id)Society::movements($v)->where('id',$id)->update(['state'=>'confirmed','decided_at'=>now()]);else $this->access->notify($member,'society_movement',['vehicle_id'=>$vehicle,'movement_id'=>$id]);
            return $id;
        },3);return $this->reply(['movement_id'=>$id],201);
    }
    private function validateMovement(object $v,object $row):void{
        $base=Society::movements($v)->where('member_id',$row->member_id)->where('state','confirmed');
        if($row->kind==='capital_return'){
            $capital=(int)(clone $base)->where('kind','contribution')->sum('amount_cents')-(int)(clone $base)->where('kind','capital_return')->sum('amount_cents');abort_if((int)$row->amount_cents>$capital,422,'Restituição excede capital confirmado.');
        }
        if($row->kind==='reimbursement'){
            $entry=DB::table('repasse_case_financial_entries')->where('tenant_id',$v->tenant_id)->where('repasse_case_id',$v->id)->where('id',$row->entry_id)->lockForUpdate()->firstOrFail();
            abort_unless($entry->kind==='expense'&&$entry->status==='realized'&&$entry->voided_at===null&&(int)$entry->paid_by_user_id===(int)$row->member_id,422,'Custo realizado do sócio obrigatório.');
            $paid=(int)(clone $base)->where('kind','reimbursement')->where('entry_id',$row->entry_id)->sum('amount_cents');
            abort_if($paid+(int)$row->amount_cents>(int)$entry->amount_cents,422,'Reembolso excede custo.');
        }
    }
    public function respondMovement(Request $r,int $vehicle,int $movement):JsonResponse{
        $u=$this->actor($r);$d=$r->validate(['accept'=>['required','boolean']]);
        DB::transaction(function()use($u,$d,$vehicle,$movement){
            $v=$this->vehicle($vehicle,true);$row=Society::movements($v)->where('id',$movement)->lockForUpdate()->firstOrFail();
            abort_unless((int)$row->member_id===(int)$u->id,404);abort_unless($row->state==='pending',409);
            Society::assertMutable((int)$v->tenant_id,$vehicle);
            if($d['accept'])$this->validateMovement($v,$row);
            Society::movements($v)->where('id',$movement)->update(['state'=>$d['accept']?'confirmed':'declined','decided_at'=>now(),'updated_at'=>now()]);
        },3);return $this->reply(['accepted'=>$d['accept']]);
    }
    private function resolutionEvent(object $v,object $row,object $actor,string $event,string $reason):void {
        DB::table('vehicle_society_resolution_events')->insert(['tenant_id'=>$v->tenant_id,'vehicle_id'=>$v->id,'movement_id'=>$row->id,'actor_id'=>$actor->id,'event'=>$event,'reason'=>$reason,'created_at'=>now()]);
    }

    /** Cancelling a pending declaration or rejecting a proposed reversal never changes a confirmed balance. */
    public function resolveMovement(Request $r,int $vehicle,int $movement):JsonResponse {
        $u=$this->actor($r);
        $d=$r->validate(['action'=>['required',Rule::in(['cancel_pending','withdraw_reversal','decline_reversal'])],'reason'=>['required','string','min:5','max:500']]);
        $reason=trim($d['reason']);abort_unless(mb_strlen($reason)>=5,422);
        DB::transaction(function()use($u,$d,$reason,$vehicle,$movement){
            $v=$this->vehicle($vehicle,true);$row=Society::movements($v)->where('id',$movement)->lockForUpdate()->firstOrFail();
            $owner=$this->owner($u,$v);$member=(int)$row->member_id===(int)$u->id;
            abort_unless($owner||$member,404);
            Society::assertMutable((int)$v->tenant_id,$vehicle);
            if($d['action']==='cancel_pending'){
                abort_unless($owner,403);
                abort_unless($row->state==='pending',409);
                Society::movements($v)->where('id',$movement)->update(['state'=>'cancelled','decided_at'=>now(),'updated_at'=>now()]);
            }else{
                abort_unless($row->state==='confirmed'&&$row->reversal_requested_by!==null,409);
                $requester=(int)$row->reversal_requested_by===(int)$u->id;
                abort_unless($d['action']==='withdraw_reversal'?$requester:!$requester,403);
                // Preserve the original reason even for requests created before this audit table.
                $last=DB::table('vehicle_society_resolution_events')->where('tenant_id',$v->tenant_id)->where('vehicle_id',$v->id)->where('movement_id',$movement)->orderByDesc('id')->first();
                if(!$last||$last->event!=='reversal_requested')$this->resolutionEvent($v,$row,(object)['id'=>$row->reversal_requested_by],'reversal_proposal_preserved',(string)$row->reversal_reason);
                Society::movements($v)->where('id',$movement)->update(['reversal_requested_by'=>null,'reversal_requested_at'=>null,'reversal_reason'=>null,'updated_at'=>now()]);
            }
            $this->resolutionEvent($v,$row,$u,$d['action'],$reason);
            $other=$owner?(int)$row->member_id:(int)$v->created_by;
            if($other!==(int)$u->id)$this->access->notify($other,'society_movement_resolved',['vehicle_id'=>$vehicle,'movement_id'=>$movement]);
        },3);
        return $this->reply(['registered'=>true]);
    }

    public function reverse(Request $r,int $vehicle,int $movement):JsonResponse{
        $u=$this->actor($r);$d=$r->validate(['reason'=>['required','string','min:5','max:500']]);
        DB::transaction(function()use($u,$d,$vehicle,$movement){
            $v=$this->vehicle($vehicle,true);$row=Society::movements($v)->where('id',$movement)->lockForUpdate()->firstOrFail();$owner=$this->owner($u,$v);
            abort_unless(mb_strlen(trim($d['reason']))>=5,422);
            abort_unless($owner||(int)$row->member_id===(int)$u->id,404);abort_unless($row->state==='confirmed',409);
            Society::assertMutable((int)$v->tenant_id,$vehicle);
            if($row->reversal_requested_by===null){$this->resolutionEvent($v,$row,$u,'reversal_requested',trim($d['reason']));Society::movements($v)->where('id',$movement)->update(['reversal_requested_by'=>$u->id,'reversal_requested_at'=>now(),'reversal_reason'=>trim($d['reason']),'updated_at'=>now()]);if((int)$row->created_by!==(int)$row->member_id){$this->access->notify($owner?(int)$row->member_id:(int)$v->created_by,'society_reversal',['vehicle_id'=>$vehicle,'movement_id'=>$movement]);return;}}
            else abort_unless((int)$row->reversal_requested_by!==(int)$u->id||(int)$row->created_by===(int)$row->member_id,409,'Aguardando outra parte.');
            if($row->kind==='contribution'){$base=Society::movements($v)->where('member_id',$row->member_id)->where('state','confirmed');$balance=(int)(clone $base)->where('kind','contribution')->sum('amount_cents')-(int)(clone $base)->where('kind','capital_return')->sum('amount_cents');abort_if($balance<(int)$row->amount_cents,422,'Estorne restituições antes do aporte.');}
            $this->resolutionEvent($v,$row,$u,'reversal_confirmed',trim($d['reason']));
            Society::movements($v)->where('id',$movement)->update(['state'=>'reversed','reversed_at'=>now(),'updated_at'=>now()]);
        },3);return $this->reply(['registered'=>true]);
    }
}
