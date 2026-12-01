<?php

namespace App\Services;

use App\Support\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Scoped directory for operational assignment, not an identity administration API. */
final class WorkspaceDirectory
{
    public static function active(?int $tenantId = null): Builder
    {
        $tenant = $tenantId ?? TenantContext::requireId();
        $q = DB::table('users')->where('users.is_active', true)->whereNull('users.privacy_closed_at');
        if (! WorkspacePilot::enabled()) {
            return $q->where('users.tenant_id', $tenant);
        }

        return $q->whereExists(function ($home): void {
            $home->selectRaw('1')->from('workspace_memberships as hm')
                ->whereColumn('hm.user_id', 'users.id')->whereColumn('hm.tenant_id', 'users.tenant_id')
                ->where('hm.state', 'active')->whereNull('hm.revoked_at');
        })->whereExists(function ($m) use ($tenant): void {
            $m->selectRaw('1')->from('workspace_memberships as wm')
                ->whereColumn('wm.user_id', 'users.id')->where('wm.tenant_id', $tenant)
                ->where('wm.state', 'active')->whereNull('wm.revoked_at');
        })->whereExists(function ($t): void {
            $t->selectRaw('1')->from('tenants as home')
                ->whereColumn('home.id', 'users.tenant_id')->where('home.is_active', true);
        })->whereExists(function ($t) use ($tenant): void {
            $t->selectRaw('1')->from('tenants as active_space')
                ->where('active_space.id', $tenant)->where('active_space.is_active', true);
        });
    }

    public static function permitted(string $permission, ?int $tenantId = null): Builder
    {
        $tenant = $tenantId ?? TenantContext::requireId();
        $q = self::active($tenant);
        return $q->where(function ($scope) use ($tenant, $permission): void {
            $scope->where(function ($primary) use ($tenant, $permission): void {
                $primary->where('users.tenant_id', $tenant)->whereExists(function ($roles) use ($tenant, $permission): void {
                    $roles->selectRaw('1')->from('role_user as ru')
                        ->join('roles as r', 'r.id', '=', 'ru.role_id')
                        ->join('permission_role as pr', 'pr.role_id', '=', 'r.id')
                        ->join('permissions as p', 'p.id', '=', 'pr.permission_id')
                        ->whereColumn('ru.user_id', 'users.id')->where('p.key', $permission)
                        ->where(fn ($local) => $local->where('r.tenant_id', $tenant)
                            ->orWhere(fn ($global) => $global->whereNull('r.tenant_id')->where('r.slug', 'platform_admin')));
                });
            });
            if (WorkspacePilot::enabled()) {
                $scope->orWhere(function ($secondary) use ($tenant, $permission): void {
                    $secondary->where('users.tenant_id', '!=', $tenant)->whereExists(function ($roles) use ($tenant, $permission): void {
                        $roles->selectRaw('1')->from('workspace_membership_roles as wr')
                            ->join('roles as r', 'r.id', '=', 'wr.role_id')
                            ->join('permission_role as pr', 'pr.role_id', '=', 'r.id')
                            ->join('permissions as p', 'p.id', '=', 'pr.permission_id')
                            ->whereColumn('wr.user_id', 'users.id')->where('wr.tenant_id', $tenant)
                            ->where('r.tenant_id', $tenant)->where('p.key', $permission);
                    });
                });
            }
        });
    }

    public static function can(int $userId, string $permission, ?int $tenantId = null): bool
    {
        return self::permitted($permission, $tenantId)->where('users.id', $userId)->exists();
    }
}
