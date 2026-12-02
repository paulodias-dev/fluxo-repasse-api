<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PlatformWorkspaceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['search' => ['sometimes', 'nullable', 'string', 'max:100'], 'page' => ['sometimes', 'integer', 'min:1']]);
        $active = DB::table('workspace_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.state', 'active')->whereNull('m.revoked_at')->where('u.is_active', true)->whereNull('u.privacy_closed_at');
        $perTenant = (clone $active)->select('m.tenant_id')->selectRaw('COUNT(DISTINCT m.user_id) AS linked_identities')
            ->groupBy('m.tenant_id');
        $multi = (clone $active)->select('m.user_id')->groupBy('m.user_id')->havingRaw('COUNT(DISTINCT m.tenant_id) > 1');
        $rows = DB::table('tenants as t')->leftJoin('workspace_profiles as p', 'p.tenant_id', '=', 't.id')
            ->leftJoinSub($perTenant, 'm', fn ($join) => $join->on('m.tenant_id', '=', 't.id'))
            ->select('t.id', 't.name', 't.is_active')->selectRaw("COALESCE(p.kind, 'legacy') AS kind, COALESCE(m.linked_identities, 0) AS linked_identities");
        if (! empty($data['search'])) $rows->where('t.name', 'like', '%'.trim($data['search']).'%');
        return response()->json([
            'summary' => [
                'identities' => DB::table('users')->where('is_active', true)->whereNull('privacy_closed_at')->count(),
                'linked_identities' => (clone $active)->distinct()->count('m.user_id'),
                'active_membership_records' => (clone $active)->count(),
                'multiworkspace_identities' => DB::query()->fromSub($multi, 'multi')->count(),
                'workspaces' => DB::table('tenants')->count(),
                'pilot_enabled' => \App\Services\WorkspacePilot::enabled(),
            ],
            'registry' => app(\App\Services\WorkspaceMembershipRegistry::class)->inspect(),
            'workspaces' => $rows->orderBy('t.id')->paginate(30),
        ])->header('Cache-Control', 'no-store, private');
    }
}
