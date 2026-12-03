<?php
namespace App\Http\Controllers\Api\V1;
use App\Http\Controllers\Controller;
use App\Services\ActivationMilestones;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

final class WorkspaceActivationController extends Controller
{
    public function show(Request $request):JsonResponse
    {
        abort_unless($request->user('api')->hasPermission('cases.manage'),403);
        $tenant=TenantContext::requireId();
        $data=ActivationMilestones::progress($tenant);
        // Commercial milestones are never disclosed to ordinary operators.
        if(!\App\Services\WorkspaceBillingAuthority::canManage($request->user('api'),$tenant)){
            unset($data['checkout_created'],$data['payment_verified']);
            $data['first_observed']=$data['first_observed']->only(['vehicle_created','expense_created']);
        }
        return response()->json(['data'=>$data])->header('Cache-Control','no-store, private');
    }
}
