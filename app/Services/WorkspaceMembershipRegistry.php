<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Carbon\CarbonInterface;
use LogicException;

/**
 * Registry of the original identity link. Outside the local/testing pilot,
 * only that link authorizes JWTs. Secondary authorization is exclusively
 * evaluated by WorkspacePilot, including its version and scoped roles.
 */
final class WorkspaceMembershipRegistry
{
    public static function registerPrimary(User $user): void
    {
        if ((int) $user->tenant_id <= 0 || ! $user->exists) {
            throw new LogicException('Não é possível registrar vínculo sem identidade e empresa.');
        }

        $now = now();
        DB::table('workspace_memberships')->insert([
            'user_id' => $user->id,
            'tenant_id' => $user->tenant_id,
            'state' => $user->privacy_closed_at === null ? 'active' : 'revoked',
            'origin' => 'created',
            'joined_at' => $user->created_at ?? $now,
            'revoked_at' => $user->privacy_closed_at,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public static function allowsPrimary(User $user, int $tenantId): bool
    {
        if ($tenantId <= 0 || (int) $user->tenant_id !== $tenantId
            || ! $user->is_active || $user->privacy_closed_at !== null) {
            return false;
        }

        $membership = DB::table('workspace_memberships')->where('user_id', $user->id)
            ->where('tenant_id', $tenantId)->first(['state', 'revoked_at']);
        // Compatibility applies ONLY to a missing row during migration. An
        // explicitly revoked or invalid grant can never regain access via flag.
        if ($membership === null) {
            return ! config('auth.require_workspace_membership');
        }

        return $membership->state === 'active' && $membership->revoked_at === null;
    }

    public static function primary(User $user, int $tenantId): ?object
    {
        if ($tenantId <= 0 || (int) $user->tenant_id !== $tenantId
            || ! $user->is_active || $user->privacy_closed_at !== null) {
            return null;
        }

        return DB::table('workspace_memberships as m')
            ->join('tenants as t', 't.id', '=', 'm.tenant_id')
            ->where('m.user_id', $user->id)
            ->where('m.tenant_id', $tenantId)
            ->where('m.state', 'active')
            ->whereNull('m.revoked_at')
            ->where('t.is_active', true)
            ->first(['t.id', 't.name', 't.slug', 'm.id as membership_id']);
    }

    public static function revokeAll(int $userId, CarbonInterface $now): void
    {
        // Called inside the approved privacy-closure transaction. Keep history.
        DB::table('workspace_memberships')->where('user_id', $userId)
            ->where('state', '!=', 'revoked')
            ->update(['state' => 'revoked', 'revoked_at' => $now, 'updated_at' => $now]);
    }

    /** Read-only, count-only migration readiness; NOT a multiworkspace certification. */
    public function inspect(): array
    {
        $missing = DB::table('users as u')->whereNotExists(function ($q): void {
            $q->selectRaw('1')->from('workspace_memberships as m')
                ->whereColumn('m.user_id', 'u.id')->whereColumn('m.tenant_id', 'u.tenant_id');
        })->count();

        $invalidActivePrimary = DB::table('users as u')
            ->join('workspace_memberships as m', function ($j): void {
                $j->on('m.user_id', '=', 'u.id')->on('m.tenant_id', '=', 'u.tenant_id');
            })->where('u.is_active', true)->whereNull('u.privacy_closed_at')
            ->where(function ($q): void {
                $q->where('m.state', '!=', 'active')->orWhereNotNull('m.revoked_at');
            })->count();

        $closedGrants = DB::table('workspace_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->whereNotNull('u.privacy_closed_at')->where('m.state', '!=', 'revoked')->count();

        $secondary = DB::table('workspace_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->whereColumn('m.tenant_id', '!=', 'u.tenant_id')->where('m.state', '!=', 'revoked')->count();

        $crossTenantRoles = DB::table('role_user as ru')->join('roles as r', 'r.id', '=', 'ru.role_id')
            ->join('users as u', 'u.id', '=', 'ru.user_id')->whereNotNull('r.tenant_id')
            ->whereColumn('r.tenant_id', '!=', 'u.tenant_id')->count();

        $invalidState = DB::table('workspace_memberships')->where(function ($q): void {
            $q->whereNotIn('state', ['active', 'revoked'])
                ->orWhere(fn ($s) => $s->where('state', 'active')->whereNotNull('revoked_at'))
                ->orWhere(fn ($s) => $s->where('state', 'revoked')->whereNull('revoked_at'));
        })->count();

        $invalidSecondaryRoles = DB::table('workspace_membership_roles as wr')->join('roles as r', 'r.id', '=', 'wr.role_id')
            ->where(fn ($q) => $q->whereNull('r.tenant_id')->orWhereColumn('r.tenant_id', '!=', 'wr.tenant_id')
                ->orWhere(fn ($role) => $role->whereNotIn('r.slug', ['tenant_admin', 'tenant_user'])
                    ->whereRaw('SUBSTR(r.slug, 1, 17) != ?', [WorkspacePilot::CUSTOM_ROLE_PREFIX])))->count();
        $missingSecondaryRoles = DB::table('workspace_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->whereColumn('m.tenant_id', '!=', 'u.tenant_id')->where('m.state', 'active')->whereNull('m.revoked_at')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('workspace_membership_roles as wr')
                ->join('roles as r', 'r.id', '=', 'wr.role_id')
                ->whereColumn('wr.user_id', 'm.user_id')->whereColumn('wr.tenant_id', 'm.tenant_id')
                ->whereColumn('r.tenant_id', 'm.tenant_id')
                ->where(fn ($role) => $role->whereIn('r.slug', ['tenant_admin', 'tenant_user'])
                    ->orWhereRaw('SUBSTR(r.slug, 1, 17) = ?', [WorkspacePilot::CUSTOM_ROLE_PREFIX])))->count();
        $invalidVersions = DB::table('workspace_memberships')->where('context_version', '<', 1)->count();
        $operatorSecondary = DB::table('workspace_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->whereColumn('m.tenant_id', '!=', 'u.tenant_id')->where('m.state', 'active')->whereNull('m.revoked_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('role_user as ru')->join('roles as r', 'r.id', '=', 'ru.role_id')
                ->whereColumn('ru.user_id', 'm.user_id')->whereNull('r.tenant_id')->where('r.slug', 'platform_admin'))->count();
        $personalOtherMembers = DB::table('workspace_memberships as m')->join('workspace_profiles as p', 'p.tenant_id', '=', 'm.tenant_id')
            ->where('p.kind', 'personal')->whereColumn('m.user_id', '!=', 'p.owner_user_id')
            ->where('m.state', 'active')->whereNull('m.revoked_at')->count();

        $counts = [
            'missing_primary' => $missing,
            'invalid_active_primary' => $invalidActivePrimary,
            'closed_identity_grants' => $closedGrants,
            'non_revoked_secondary' => $secondary,
            'cross_tenant_role_links' => $crossTenantRoles,
            'invalid_membership_state' => $invalidState,
            'invalid_secondary_role_links' => $invalidSecondaryRoles,
            'secondary_without_valid_role' => $missingSecondaryRoles,
            'invalid_context_versions' => $invalidVersions,
            'operator_secondary_links' => $operatorSecondary,
            'personal_wallet_other_members' => $personalOtherMembers,
        ];

        // Keep the legacy strict primary-only gate unchanged. A separate diagnostic
        // distinguishes consistent secondary records from the actual production rollout.
        $structural = $counts;
        unset($structural['non_revoked_secondary']);
        return [
            'schema' => 'fluxo-repasse-workspace-registry-v1',
            'registry_consistent_with_secondary' => array_sum($structural) === 0,
            'pilot_enabled' => WorkspacePilot::enabled(),
            'production_switching_ready' => false,
            'primary_registry_ready' => array_sum($counts) === 0,
            'switching_ready' => false,
            'enforcement_enabled' => (bool) config('auth.require_workspace_membership'),
            'users' => DB::table('users')->count(),
            'memberships' => DB::table('workspace_memberships')->count(),
            'revoked_invited_memberships' => DB::table('workspace_memberships')->where('origin', 'pilot_invitation')
                ->where('state', 'revoked')->whereNotNull('revoked_at')->count(),
            'issues' => $counts,
        ];
    }
}
