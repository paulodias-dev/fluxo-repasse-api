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
        $catalog=$enabled?NativeStoreBilling::catalogFor(TenantContext::requireId(),$v['channel']):['offers'=>[],'can_prepare'=>false,'checkout_state'=>'unavailable'];
        return response()->json(['enabled'=>$enabled,'environment'=>'native_test']+$catalog)->header('Cache-Control','no-store, private');
    }
    public function prepare(Request $request,NativeStoreBilling $service) {
        $this->actor($request);$v=$request->validate(['channel'=>'required|in:apple,google_play','product_id'=>'required|string|max:120','expected_contract_cents'=>'sometimes|integer|min:1','offer_digest'=>'sometimes|regex:/^[a-f0-9]{64}$/','tenant_id'=>'prohibited','workspace_id'=>'prohibited','user_id'=>'prohibited']);
        return response()->json(['data'=>$service->prepare($request,TenantContext::requireId(),$v['channel'],$v['product_id'],isset($v['expected_contract_cents'])?(int)$v['expected_contract_cents']:null,$v['offer_digest']??null)])->header('Cache-Control','no-store, private');
    }
    public function verify(Request $request,NativeStoreBilling $service) {
        $this->actor($request);$v=$request->validate(['channel'=>'required|in:apple,google_play','reference'=>'required|string|max:4096','tenant_id'=>'prohibited','workspace_id'=>'prohibited','user_id'=>'prohibited']);
        abort_unless($v['channel']==='apple'?preg_match('/^[0-9]{1,32}$/D',$v['reference']):preg_match('/^[a-zA-Z0-9._~:\-]{10,4096}$/D',$v['reference']),422);
        return response()->json(['data'=>$service->sync(TenantContext::requireId(),$v['channel'],$v['reference'],$request)])->header('Cache-Control','no-store, private');
    }
}
