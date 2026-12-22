<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\PrivacyProfileClosure;
use App\Services\PlatformVehicleAccess;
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

        return response()->json(['data' => $result + ['review_sha' => self::fingerprint($result)]])->header('Cache-Control', 'no-store, private');
    }

    private static function fingerprint(array $result): string
    {
        $blockers = $result['blockers'];
        sort($blockers);
        return hash('sha256', json_encode([$result['status'], $blockers], JSON_THROW_ON_ERROR));
    }

    public function reviews(Request $request, int $deletion): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        abort_unless(DB::table('account_deletion_requests')->where('id', $deletion)->exists(), 404);
        return response()->json(DB::table('platform_privacy_reviews')->where('deletion_id', $deletion)->orderByDesc('id')
            ->paginate(25, ['id', 'actor_id', 'decision', 'request_status', 'blockers', 'reason', 'created_at'])
            ->through(function ($row) {
                $row->blockers = json_decode($row->blockers, true);
                return $row;
            }))->header('Cache-Control', 'no-store, private');
    }

    public function review(Request $request, int $deletion, PrivacyProfileClosure $closure): JsonResponse
    {
        $data = PlatformVehicleAccess::confirmation($request, [
            'decision' => ['required', Rule::in(['reviewed', 'follow_up'])],
            'expected_sha' => ['required', 'regex:/^[a-f0-9]{64}$/'],
        ]);
        abort_unless(DB::table('account_deletion_requests')->where('id', $deletion)->exists(), 404);
        $id = DB::transaction(function () use ($request, $deletion, $closure, $data): int {
            $result = $closure->inspect($deletion, false);
            abort_unless(in_array($result['status'], ['pending', 'processing'], true)
                && hash_equals(self::fingerprint($result), $data['expected_sha']), 409, 'A solicitação ou os bloqueios mudaram. Atualize a análise.');
            return DB::table('platform_privacy_reviews')->insertGetId([
                'deletion_id' => $deletion, 'actor_id' => $request->user('api')->id,
                'decision' => $data['decision'], 'request_status' => $result['status'],
                'blockers' => json_encode($result['blockers'], JSON_THROW_ON_ERROR),
                'reason' => trim($data['reason']), 'created_at' => now(),
            ]);
        }, 3);
        return response()->json(['data' => ['id' => $id, 'decision' => $data['decision']]], 201)->header('Cache-Control', 'no-store, private');
    }
}
