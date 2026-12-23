<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\NativeCheckoutRecovery;
use App\Services\NativeStoreBilling;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class NativeRecoveryController
{
    public function request(Request $request) {
        $request->validate(['confirmed'=>'required|accepted','tenant_id'=>'prohibited','workspace_id'=>'prohibited','user_id'=>'prohibited']);
        return response()->json(['data'=>NativeCheckoutRecovery::request($request)])->header('Cache-Control','no-store, private');
    }
    public function index(Request $request) {
        if(!NativeStoreBilling::enabled())return response()->json(['enabled'=>false,'data'=>[],'current_page'=>1,'last_page'=>1])->header('Cache-Control','no-store, private');
        $v=$request->validate(['status'=>'sometimes|in:requested,archived,reconciled','page'=>'sometimes|integer|min:1']);
        $q=DB::table('native_checkout_recoveries as r')->join('tenants as t','t.id','=','r.tenant_id')
            ->select('r.id','r.tenant_id','t.name as company','r.channel','r.status','r.created_at','r.resolved_at');
        if(isset($v['status']))$q->where('r.status',$v['status']);
        return response()->json($q->orderByDesc('r.created_at')->orderByDesc('r.id')->paginate(30))->header('Cache-Control','no-store, private');
    }
    public function archive(Request $request,string $recovery) {
        $v=$request->validate(['password'=>'sometimes|nullable|string|max:1024','reason'=>'sometimes|nullable|string|max:500','confirmed'=>'required|accepted']);
        if (filled($v['password'] ?? null)) {
            abort_unless(Hash::check($v['password'],$request->user('api')->password),403,'Confirmação de senha inválida.');
        }
        $reason=trim((string)($v['reason']??''));
        return response()->json(['data'=>NativeCheckoutRecovery::archive($request,$recovery,$reason!==''?$reason:'Revisão sandbox pelo administrador autenticado.')])->header('Cache-Control','no-store, private');
    }
}
