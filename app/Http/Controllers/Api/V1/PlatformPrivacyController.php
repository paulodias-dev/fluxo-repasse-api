<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\PrivacyProfileClosure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class PlatformPrivacyController
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', Rule::in(['pending', 'processing', 'cancelled', 'profile_closed'])],
            'page' => ['sometimes', 'integer', 'min:1']]);
        $rows = DB::table('account_deletion_requests')->where('status', $data['status'] ?? 'pending')
            ->orderBy('requested_at')->orderBy('id')->paginate(25, ['id', 'status', 'requested_at', 'cancelled_at', 'profile_closed_at']);

        return response()->json($rows)->header('Cache-Control', 'no-store, private');
    }

    public function preview(int $deletion, PrivacyProfileClosure $closure): JsonResponse
    {
        abort_unless(DB::table('account_deletion_requests')->where('id', $deletion)->exists(), 404);
        $result = $closure->inspect($deletion, false);

        return response()->json(['data' => $result])->header('Cache-Control', 'no-store, private');
    }
}
