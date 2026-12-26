<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\LookupCreditPurchaseService;
use App\Support\TenantContext;
use Illuminate\Http\Request;

final class LookupCreditBillingController
{
    public function __construct(private readonly LookupCreditPurchaseService $purchases) {}

    public function catalog(Request $request)
    {
        $tenant = TenantContext::requireId();

        return response()->json([
            'data' => $this->purchases->catalog($tenant, $request->user('api')),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function checkout(Request $request)
    {
        $data = $request->validate([
            'tenant_id' => 'prohibited',
            'workspace_id' => 'prohibited',
            'user_id' => 'prohibited',
            'product_code' => 'required|string|max:60|regex:/^[a-zA-Z0-9_-]+$/',
            'units' => 'required|integer|min:1|max:100',
            'request_key' => 'required|uuid',
            'expected_unit_price_cents' => 'required|integer|min:1|max:999999999',
        ]);

        return response()->json(
            $this->purchases->checkout($request, $data),
        )->header('Cache-Control', 'no-store, private');
    }

    public function history(Request $request)
    {
        return response()->json(
            $this->purchases->history(TenantContext::requireId(), $request),
        )->header('Cache-Control', 'no-store, private');
    }

    public function usage(Request $request)
    {
        return response()->json(
            $this->purchases->usage(TenantContext::requireId(), $request),
        )->header('Cache-Control', 'no-store, private');
    }
}
