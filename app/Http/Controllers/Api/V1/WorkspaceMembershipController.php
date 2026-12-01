<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\WorkspaceMembershipRegistry;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class WorkspaceMembershipController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user('api');
        $current = TenantContext::requireId();
        $membership = WorkspaceMembershipRegistry::primary($user, $current);

        if (! $membership) {
            return response()->json([
                'message' => 'Vínculo do espaço atual indisponível.',
                'code' => 'workspace_registry_unavailable',
            ], 409)->header('Cache-Control', 'no-store, private');
        }

        return response()->json([
            'data' => [[
                'id' => (int) $membership->id,
                'name' => $membership->name,
                'slug' => $membership->slug,
                'membership_id' => (int) $membership->membership_id,
                'roles' => $user->roles()->where('roles.tenant_id', $current)->pluck('slug')->values()->all(),
                'current' => true,
            ]],
            'current_workspace_id' => $current,
            'switching_enabled' => false,
        ])->header('Cache-Control', 'no-store, private');
    }
}
