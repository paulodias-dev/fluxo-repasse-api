<?php

namespace App\Services;

use App\Support\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A directory of active operational identities in the verified workspace, never the global directory. */
final class WorkspaceAssignees
{
    public static function query(): Builder
    {
        $tenant = TenantContext::requireId();
        $pilot = WorkspacePilot::enabled();
        $required = (bool) config('auth.require_workspace_membership');
        return DB::table('users as identity')->where('identity.is_active', true)->whereNull('identity.privacy_closed_at')
            ->where(function ($scope) use ($tenant, $pilot, $required): void {
                $scope->where(function ($primary) use ($tenant, $required): void {
                    $primary->where('identity.tenant_id', $tenant)
                        ->where(function ($membership) use ($tenant, $required): void {
                            $membership->whereExists(fn ($q) => $q->selectRaw('1')->from('workspace_memberships as m')
                                ->whereColumn('m.user_id', 'identity.id')->where('m.tenant_id', $tenant)
                                ->where('m.state', 'active')->whereNull('m.revoked_at'));
                            if (! $required) {
                                $membership->orWhereNotExists(fn ($q) => $q->selectRaw('1')->from('workspace_memberships as m')
                                    ->whereColumn('m.user_id', 'identity.id')->where('m.tenant_id', $tenant));
                            }
                        })
                        ->whereExists(fn ($q) => $q->selectRaw('1')->from('role_user as ru')
                            ->join('roles as r', 'r.id', '=', 'ru.role_id')
                            ->join('permission_role as pr', 'pr.role_id', '=', 'r.id')
                            ->join('permissions as p', 'p.id', '=', 'pr.permission_id')
                            ->whereColumn('ru.user_id', 'identity.id')->where('p.key', 'cases.manage')
                            ->where(fn ($roles) => $roles->where('r.tenant_id', $tenant)
                                ->orWhere(fn ($g) => $g->whereNull('r.tenant_id')->where('r.slug', 'platform_admin'))));
                });
                if ($pilot) {
                    $scope->orWhere(function ($secondary) use ($tenant): void {
                        $secondary->where('identity.tenant_id', '!=', $tenant)->whereNotNull('identity.email_verified_at')
                            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('role_user as ru')
                                ->join('roles as r', 'r.id', '=', 'ru.role_id')->whereColumn('ru.user_id', 'identity.id')
                                ->whereNull('r.tenant_id')->where('r.slug', 'platform_admin'))
                            ->whereExists(fn ($q) => $q->selectRaw('1')->from('workspace_memberships as m')
                                ->whereColumn('m.user_id', 'identity.id')->where('m.tenant_id', $tenant)
                                ->where('m.state', 'active')->whereNull('m.revoked_at'))
                            ->whereExists(fn ($q) => $q->selectRaw('1')->from('workspace_membership_roles as wr')
                                ->join('roles as r', 'r.id', '=', 'wr.role_id')
                                ->join('permission_role as pr', 'pr.role_id', '=', 'r.id')
                                ->join('permissions as p', 'p.id', '=', 'pr.permission_id')
                                ->whereColumn('wr.user_id', 'identity.id')->where('wr.tenant_id', $tenant)
                                ->where('r.tenant_id', $tenant)->where('p.key', 'cases.manage')
                                ->where(fn ($roles) => $roles->whereIn('r.slug', ['tenant_admin', 'tenant_user'])
                                    ->orWhereRaw('SUBSTR(r.slug, 1, 17) = ?', [WorkspacePilot::CUSTOM_ROLE_PREFIX])));
                    });
                }
            })->select('identity.id', 'identity.name');
    }

    public static function validate(?int $id): void
    {
        if ($id !== null && ! self::query()->where('identity.id', $id)->exists()) {
            throw ValidationException::withMessages(['assigned_to' => 'Responsável sem acesso à operação deste espaço.']);
        }
    }
}
