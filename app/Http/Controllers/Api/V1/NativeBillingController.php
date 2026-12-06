<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\NativeStoreBilling;
use App\Services\NativeStoreVerifier;
use App\Services\WorkspaceBillingAuthority;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class NativeBillingController
{
    private function actor(Request $request) {
        $u=$request->user('api');$tenant=TenantContext::requireId();
        abort_unless(WorkspaceBillingAuthority::canManage($u,$tenant),403);
        return $u;
    }
    public function catalog(Request $request) {
        $this->actor($request);
        $v=$request->validate(['channel'=>'required|in:apple,google_play']);
        $enabled=NativeStoreBilling::enabled()&&NativeStoreVerifier::configured($v['channel']);
        return response()->json(['enabled'=>$enabled,'environment'=>'native_test','offers'=>$enabled?NativeStoreBilling::offers($v['channel']):[],
            'can_prepare'=>$enabled&&!NativeStoreBilling::hasOpen(TenantContext::requireId())&&!NativeStoreBilling::reservationActive(TenantContext::requireId())&&!(DB::table('saas_subscriptions')->where('tenant_id',TenantContext::requireId())->whereIn('environment',['production','test'])->where(fn($q)=>$q->where('paid_until','>',now())->orWhereNotIn('status',['cancelled','expired']))->exists())&&((bool)DB::table('saas_commercial_settings')->where('id',1)->value('checkout_enabled'))])->header('Cache-Control','no-store, private');
    }
    public function prepare(Request $request,NativeStoreBilling $service) {
        $this->actor($request);$v=$request->validate(['channel'=>'required|in:apple,google_play','product_id'=>'required|string|max:120','expected_contract_cents'=>'sometimes|integer|min:1','tenant_id'=>'prohibited','workspace_id'=>'prohibited','user_id'=>'prohibited']);
        return response()->json(['data'=>$service->prepare($request,TenantContext::requireId(),$v['channel'],$v['product_id'],isset($v['expected_contract_cents'])?(int)$v['expected_contract_cents']:null)])->header('Cache-Control','no-store, private');
    }
    public function verify(Request $request,NativeStoreBilling $service) {
        $this->actor($request);$v=$request->validate(['channel'=>'required|in:apple,google_play','reference'=>'required|string|max:4096','tenant_id'=>'prohibited','workspace_id'=>'prohibited','user_id'=>'prohibited']);
        abort_unless($v['channel']==='apple'?preg_match('/^[0-9]{1,32}$/D',$v['reference']):preg_match('/^[a-zA-Z0-9._~:\-]{10,4096}$/D',$v['reference']),422);
        return response()->json(['data'=>$service->sync(TenantContext::requireId(),$v['channel'],$v['reference'],$request)])->header('Cache-Control','no-store, private');
    }
}
