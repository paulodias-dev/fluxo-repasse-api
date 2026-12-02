<?php
namespace App\Http\Controllers\Api\V1;
use App\Services\CollaborationAccess;
use App\Services\SocietyCloseout as Closeout;
use App\Services\VehicleSociety;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SocietyCloseoutController {
 public function __construct(private readonly CollaborationAccess $access){}
 private function actor(Request $r):object{$u=$this->access->actor($r);abort_unless($u->email_verified_at!==null,403);return $u;}
 private function owner(object $u,object $v):bool{return (int)$v->tenant_id===TenantContext::requireId()&&(int)$v->created_by===(int)$u->id&&$u->hasPermission('cases.manage');}
 private function vehicle(int $id,bool $lock=false):object{$q=DB::table('repasse_cases')->where('id',$id)->whereNull('admin_deleted_at');return ($lock?$q->lockForUpdate():$q)->firstOrFail();}
 private function reply(array $data,int $status=200){return response()->json(['data'=>$data,'payment_executed'=>false],$status)->header('Cache-Control','no-store, private');}
 public function preview(Request $r,int $vehicle){
    $u=$this->actor($r);
    $data=DB::transaction(function()use($u,$vehicle){$v=$this->vehicle($vehicle,true);abort_unless($this->owner($u,$v),404);VehicleSociety::assertMutable((int)$v->tenant_id,$vehicle);$s=Closeout::snapshot($v);return ['snapshot'=>$s,'sha256'=>Closeout::hash($s)];});
    return $this->reply($data);
 }
 public function propose(Request $r,int $vehicle){
    $u=$this->actor($r);$d=$r->validate(['expected_sha256'=>'required|regex:/^[a-f0-9]{64}$/','reason'=>'required|string|min:5|max:500','request_key'=>'required|uuid','external_settlement_acknowledged'=>'required|accepted']);
    $reason=trim($d['reason']);abort_if(mb_strlen($reason)<5,422);
    $id=DB::transaction(function()use($u,$vehicle,$d,$reason){
      $v=$this->vehicle($vehicle);abort_unless($this->owner($u,$v),404);DB::table('tenants')->where('id',$v->tenant_id)->lockForUpdate()->firstOrFail();$v=$this->vehicle($vehicle,true);abort_unless($this->owner($u,$v),404);
      $prior=DB::table('vehicle_society_closeouts')->where('tenant_id',$v->tenant_id)->where('request_key',$d['request_key'])->first();
      if($prior){abort_unless((int)$prior->vehicle_id===$vehicle&&hash_equals($prior->snapshot_sha256,$d['expected_sha256'])&&$prior->reason===$reason,409);return (int)$prior->id;}
      VehicleSociety::assertMutable((int)$v->tenant_id,$vehicle);$s=Closeout::snapshot($v);$hash=Closeout::hash($s);abort_unless(hash_equals($hash,$d['expected_sha256']),409,'Prestação alterada. Confira novamente.');
      $id=DB::table('vehicle_society_closeouts')->insertGetId(['tenant_id'=>$v->tenant_id,'vehicle_id'=>$vehicle,'agreement_id'=>$s['agreement_id'],'created_by'=>$u->id,'request_key'=>$d['request_key'],'snapshot_sha256'=>$hash,'snapshot_json'=>json_encode($s,JSON_THROW_ON_ERROR),'state'=>'pending','reason'=>$reason,'created_at'=>now(),'updated_at'=>now()]);
      foreach($s['lines'] as $line){$member=$line['user_id'];$self=$member===(int)$u->id;DB::table('vehicle_society_closeout_members')->insert(['tenant_id'=>$v->tenant_id,'closeout_id'=>$id,'user_id'=>$member,'net_cents'=>$line['net_cents'],'decision'=>$self?'accepted':'pending','decided_at'=>$self?now():null]);if(!$self)$this->access->notify($member,'society_closeout',['vehicle_id'=>$vehicle,'closeout_id'=>$id]);}
      return $id;
    },3);return $this->reply(['closeout_id'=>$id],201);
 }
 public function respond(Request $r,int $vehicle,int $closeout){
    $u=$this->actor($r);$d=$r->validate(['accept'=>'required|boolean','external_settlement_acknowledged'=>'sometimes|accepted']);
    abort_if($d['accept']&&!array_key_exists('external_settlement_acknowledged',$d),422,'Confirme o acerto externo.');
    DB::transaction(function()use($u,$vehicle,$closeout,$d){
      $v=$this->vehicle($vehicle,true);$row=Closeout::rows($v)->where('id',$closeout)->lockForUpdate()->firstOrFail();$m=Closeout::members($row)->where('user_id',$u->id)->lockForUpdate()->firstOrFail();
      abort_unless($row->state==='pending',409);
      if(!$d['accept']&&$this->owner($u,$v)){Closeout::rows($v)->where('id',$closeout)->update(['state'=>'cancelled','updated_at'=>now()]);return;}
      abort_unless($m->decision==='pending',409);
      Closeout::members($row)->where('id',$m->id)->update(['decision'=>$d['accept']?'accepted':'declined','decided_at'=>now()]);
      if(!$d['accept']){Closeout::rows($v)->where('id',$closeout)->update(['state'=>'declined','updated_at'=>now()]);return;}
      if(!Closeout::members($row)->where('decision','!=','accepted')->exists()){
        abort_unless(hash_equals($row->snapshot_sha256,Closeout::hash(Closeout::snapshot($v))),409,'Prestação alterada.');
        Closeout::rows($v)->where('id',$closeout)->update(['state'=>'confirmed','confirmed_at'=>now(),'updated_at'=>now()]);
      }
    },3);return $this->reply(['accepted'=>$d['accept']]);
 }
 public function reopen(Request $r,int $vehicle,int $closeout){
    $u=$this->actor($r);$d=$r->validate(['accept'=>'required|boolean','reason'=>'sometimes|string|min:5|max:500']);
    DB::transaction(function()use($u,$vehicle,$closeout,$d){
      $v=$this->vehicle($vehicle,true);$row=Closeout::rows($v)->where('id',$closeout)->lockForUpdate()->firstOrFail();$m=Closeout::members($row)->where('user_id',$u->id)->lockForUpdate()->firstOrFail();
      abort_unless(in_array($row->state,['confirmed','reopening'],true),409);
      if($row->state==='confirmed'){
        $reason=trim($d['reason']??'');abort_unless($d['accept']&&mb_strlen($reason)>=5,422,'Justifique a reabertura.');
        Closeout::rows($v)->where('id',$closeout)->update(['state'=>'reopening','reopen_reason'=>$reason,'updated_at'=>now()]);
        foreach(Closeout::members($row)->where('user_id','!=',$u->id)->pluck('user_id') as $id)$this->access->notify((int)$id,'society_closeout_reopening',['vehicle_id'=>$vehicle,'closeout_id'=>$closeout]);
      }elseif(!$d['accept']){
        Closeout::members($row)->update(['reopen_accepted_at'=>null]);Closeout::rows($v)->where('id',$closeout)->update(['state'=>'confirmed','updated_at'=>now()]);return;
      }
      Closeout::members($row)->where('id',$m->id)->update(['reopen_accepted_at'=>now()]);
      if(!Closeout::members($row)->whereNull('reopen_accepted_at')->exists())Closeout::rows($v)->where('id',$closeout)->update(['state'=>'reversed','reversed_at'=>now(),'updated_at'=>now()]);
    },3);return $this->reply(['registered'=>true]);
 }
}
