<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class NativeStoreEvents
{
    public function __construct(private readonly NativeStoreVerifier $verifier,private readonly NativeStoreBilling $billing) {}

    public static function accept(string $channel,string $eventId,?string $reference): void {
        $key=hash('sha256',$eventId);
        $row=['channel'=>$channel,'event_hash'=>$key,'reference_ciphertext'=>$reference===null?null:Crypt::encryptString($reference),
            'status'=>$reference===null?'ignored':'pending','available_at'=>now(),'created_at'=>now(),'updated_at'=>now()];
        // Never replace an existing event or its encrypted reference on redelivery.
        DB::table('native_store_events')->upsert([$row],['channel','event_hash'],['event_hash']);
    }

    private function reconcile(object $event): string {
        $reference=Crypt::decryptString($event->reference_ciphertext);
        // Signed notifications are signals only. The current provider state is the authority.
        $verified=$this->verifier->verify($event->channel,$reference);
        $account=$verified['account'];
        abort_unless(is_string($account)&&preg_match('/^[a-fA-F0-9-]{36}$/D',$account),422);
        $tenants=DB::table('tenants')->where('store_account_token',strtolower($account))->pluck('id')->all();
        $old=DB::table('native_checkout_recoveries')->where('status','archived')->where('account_hash',NativeCheckoutRecovery::accountHash($account))->pluck('tenant_id')->all();
        $ids=array_values(array_unique(array_map('intval',array_merge($tenants,$old))));
        if(count($ids)===0)return 'unlinked';
        abort_unless(count($ids)===1,409);
        // sync rechecks the provider under the tenant lock, including archived intents and replacements.
        $this->billing->sync($ids[0],$event->channel,$reference);
        return 'processed';
    }

    public function drain(int $limit=25): array {
        $result=['selected'=>0,'processed'=>0,'retry'=>0,'dead'=>0,'skipped'=>0];
        if(!NativeStoreNotificationAuth::enabled())return $result;
        // Expired final leases must not extend the retry ceiling after a worker crash.
        DB::table('native_store_events')->where('status','processing')->where('attempts','>=',8)->where('lease_until','<=',now())->update(['status'=>'dead','lease'=>null,'lease_until'=>null,'updated_at'=>now()]);
        $eligible=DB::table('native_store_events')->where('attempts','<',8)->where(function($q){
            $q->where(fn($r)=>$r->whereIn('status',['pending','retry'])->where('available_at','<=',now()))
                ->orWhere(fn($r)=>$r->where('status','processing')->where('lease_until','<=',now()));
        });
        $rows=(clone $eligible)->orderBy('available_at')->orderBy('id')->limit(max(1,min(100,$limit)))->get();
        $result['selected']=$rows->count();
        foreach($rows as $row){
            $lease=(string)Str::uuid();
            if(!(clone $eligible)->where('id',$row->id)->update(['status'=>'processing','lease'=>$lease,'lease_until'=>now()->addMinutes(5),'attempts'=>DB::raw('attempts + 1'),'updated_at'=>now()])){
                $result['skipped']++;continue;
            }
            $claimed=DB::table('native_store_events')->where('id',$row->id)->where('lease',$lease)->first();
            if(!$claimed){$result['skipped']++;continue;}
            try {
                $outcome=$this->reconcile($claimed);
                $status=$outcome==='processed'?'processed':($claimed->attempts>=8?'dead':'retry');
            }catch(\Throwable){
                $status=$claimed->attempts>=8?'dead':'retry';
            }
            $update=['status'=>$status,'lease'=>null,'lease_until'=>null,'updated_at'=>now(),
                'available_at'=>now()->addMinutes(min(240,2**min(8,(int)$claimed->attempts)))];
            if($status==='processed')$update['reference_ciphertext']=null;
            if(DB::table('native_store_events')->where('id',$row->id)->where('lease',$lease)->update($update))$result[$status]++;
            else $result['skipped']++;
        }
        return $result;
    }

    public static function metrics(): array {
        $q=DB::table('native_store_events');
        $out=['enabled'=>NativeStoreNotificationAuth::enabled()];
        foreach(['apple','google_play'] as $channel){
            $rows=(clone $q)->where('channel',$channel);
            $counts=$rows->select('status')->selectRaw('count(*) as total')->groupBy('status')->pluck('total','status');
            $out[$channel]=['pending'=>(int)($counts['pending']??0)+(int)($counts['retry']??0)+(int)($counts['processing']??0),
                'processed'=>(int)($counts['processed']??0),'dead'=>(int)($counts['dead']??0),'ignored'=>(int)($counts['ignored']??0),
                'last_received'=>(clone $q)->where('channel',$channel)->max('created_at')];
        }
        return $out;
    }
}
