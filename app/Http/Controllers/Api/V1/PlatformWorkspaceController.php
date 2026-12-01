<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Platform metadata only. Authorization is enforced by PlatformOperator. */
final class PlatformWorkspaceController
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'state' => ['sometimes', 'in:active,revoked,all'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $active = DB::table('workspace_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->join('tenants as t', 't.id', '=', 'm.tenant_id')
            ->where('m.state', 'active')->whereNull('m.revoked_at')->whereNull('u.privacy_closed_at')
            ->where('u.is_active', true)->where('t.is_active', true);
        $query = DB::table('workspace_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->join('tenants as t', 't.id', '=', 'm.tenant_id')
            ->leftJoin('workspace_profiles as p', 'p.tenant_id', '=', 't.id');
        if (($filters['state'] ?? 'all') !== 'all') $query->where('m.state', $filters['state']);
        $term = trim($filters['search'] ?? '');
        if ($term !== '') {
            $term = str_replace(['%', '_'], ['\\%', '\\_'], $term);
            $query->where(fn ($q) => $q->where('u.name', 'like', '%'.$term.'%')->orWhere('t.name', 'like', '%'.$term.'%'));
        }
        return response()->json([
            'summary' => [
                'identities' => DB::table('users')->whereNull('privacy_closed_at')->count(),
                'active_identities' => DB::table('users')->whereNull('privacy_closed_at')->where('is_active', true)->count(),
                'workspaces' => DB::table('tenants')->count(),
                'personal_workspaces' => DB::table('workspace_profiles')->where('kind', 'personal')->count(),
                'company_workspaces' => DB::table('workspace_profiles')->where('kind', 'company')->count(),
                'active_memberships' => (clone $active)->count(),
                'secondary_memberships' => (clone $active)->whereColumn('u.tenant_id', '!=', 'm.tenant_id')->count(),
                'pending_invitations' => DB::table('workspace_member_invitations')->where('state', 'pending')->where('expires_at', '>', now())->count(),
            ],
            'memberships' => $query->orderByDesc('m.id')->paginate(30, [
                'm.id', 'm.user_id', 'u.name as identity_name', 'm.tenant_id', 't.name as workspace_name',
                'u.tenant_id as primary_workspace_id', 'p.kind', 'm.state', 'm.joined_at', 'm.revoked_at',
            ]),
            'switching_enabled' => \App\Services\WorkspacePilot::enabled(),
        ])->header('Cache-Control', 'no-store, private');
    }
}
