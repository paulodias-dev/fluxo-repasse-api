<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class PlatformClientDirectory
{
    public static function members(int $company): Builder
    {
        return DB::table('users as u')->where(function (Builder $query) use ($company): void {
            $query->where('u.tenant_id', $company)->orWhereExists(function (Builder $membership) use ($company): void {
                $membership->selectRaw('1')->from('workspace_memberships as m')
                    ->whereColumn('m.user_id', 'u.id')->where('m.tenant_id', $company);
            });
        });
    }

    public static function identityColumns(): array
    {
        return ['u.id', 'u.tenant_id', 'u.name', 'u.email', 'u.phone', 'u.is_active',
            'u.privacy_closed_at', 'u.email_verified_at', 'u.created_at', 'u.last_activity',
            'u.first_observed_login', 'u.last_observed_login', 'u.last_login_method'];
    }

    public static function status(object $user): string
    {
        return $user->privacy_closed_at !== null ? 'closed' : ($user->is_active ? 'active' : 'blocked');
    }

    /** Resolve roles by explicit space, not ambient TenantContext; one batch per pivot. */
    public static function attachRoles(Collection $users, int $company): Collection
    {
        $ids = $users->pluck('id');
        $primary = DB::table('role_user as p')->join('roles as r', 'r.id', '=', 'p.role_id')
            ->whereIn('p.user_id', $ids)->where('r.tenant_id', $company)
            ->get(['p.user_id', 'r.id', 'r.slug', 'r.name'])->groupBy('user_id');
        $secondary = DB::table('workspace_membership_roles as p')->join('roles as r', 'r.id', '=', 'p.role_id')
            ->whereIn('p.user_id', $ids)->where('p.tenant_id', $company)->where('r.tenant_id', $company)
            ->get(['p.user_id', 'r.id', 'r.slug', 'r.name'])->groupBy('user_id');
        return $users->map(function ($user) use ($company, $primary, $secondary) {
            $user->status = self::status($user);
            $user->link_type = (int) $user->tenant_id === $company ? 'primary' : 'secondary';
            $user->roles = ($user->link_type === 'primary' ? $primary : $secondary)->get($user->id, collect())->values();
            return $user;
        });
    }

    public static function isOperator(int $user): bool
    {
        return DB::table('role_user as p')->join('roles as r', 'r.id', '=', 'p.role_id')
            ->where('p.user_id', $user)->whereNull('r.tenant_id')->where('r.slug', 'platform_admin')->exists();
    }

    public static function search(Builder $query, string $term, array $columns): void
    {
        if ($term === '') {
            return;
        }
        // Literal search; escaping uses an explicit cross-engine escape character.
        $needle = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
        $query->where(function (Builder $where) use ($columns, $needle): void {
            foreach ($columns as $column) {
                $where->orWhereRaw($column." LIKE ? ESCAPE '!'", [$needle]);
            }
        });
    }
}
