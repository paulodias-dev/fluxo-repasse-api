<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\PlatformVehicleAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class PlatformModerationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', Rule::in(['pending', 'resolved'])]]);
        $rows = DB::table('connection_reports')
            ->where('status', $data['status'] ?? 'pending')
            ->orderByDesc('id')->paginate(25, [
                'id', 'connection_id', 'category', 'status', 'created_at',
                'resolved_at', 'resolved_by', 'resolution',
            ]);

        return response()->json($rows)->header('Cache-Control', 'no-store, private');
    }

    public function resolve(Request $request, int $report): JsonResponse
    {
        $data = PlatformVehicleAccess::confirmation($request, ['resolution' => ['required', Rule::in(['reviewed', 'dismissed'])]]);
        DB::transaction(function () use ($request, $report, $data) {
            $row = DB::table('connection_reports')->where('id', $report)->lockForUpdate()->first();
            abort_unless($row, 404);
            if ($row->status === 'resolved') {
                abort_unless($row->resolution === $data['resolution'], 409);
                return;
            }
            DB::table('connection_reports')->where('id', $report)->update([
                'status' => 'resolved', 'resolution' => $data['resolution'],
                'resolved_by' => $request->user('api')->id, 'resolved_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('platform_client_audits')->insert([
                'actor_id' => $request->user('api')->id, 'resource' => 'connection', 'resource_id' => $report,
                'action' => 'report_resolved', 'reason' => trim($data['reason']),
                'before_json' => json_encode(['status' => $row->status], JSON_THROW_ON_ERROR),
                'after_json' => json_encode(['status' => 'resolved', 'resolution' => $data['resolution']], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        }, 3);

        return response()->json(['message' => 'Denúncia revisada.'])->header('Cache-Control', 'no-store, private');
    }
}
