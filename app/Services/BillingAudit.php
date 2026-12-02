<?php
namespace App\Services;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
final class BillingAudit {
    // Callers provide explicit safe fields. Never pass request bodies, tokens or password.
    public static function record(Request $request,string $event,string $resource,string $id,?array $before,?array $after,string $reason):void {
        DB::table('saas_billing_audits')->insert(['actor_id'=>$request->user('api')?->id,'event'=>$event,'resource'=>$resource,'resource_id'=>$id,'before_json'=>$before===null?null:json_encode($before,JSON_THROW_ON_ERROR),'after_json'=>$after===null?null:json_encode($after,JSON_THROW_ON_ERROR),'reason'=>$reason,'created_at'=>now()]);
    }
}
