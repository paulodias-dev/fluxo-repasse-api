<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\LookupCreditService;

final class LookupBillingController
{
    public function __construct(private readonly LookupCreditService $credits) {}

    public function overview()
    {
        return response()->json(['data' => $this->credits->overview()])
            ->header('Cache-Control', 'no-store, private');
    }
}
