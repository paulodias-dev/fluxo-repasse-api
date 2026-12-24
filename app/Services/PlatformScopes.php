<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Explicit grants for platform routes. Legacy operators retain their access until restricted by the console. */
final class PlatformScopes
{
    public const KEYS = [
        'analytics.read', 'operations.read', 'operations.write', 'companies.read', 'companies.write', 'identities.read', 'identities.write',
        'commercial.read', 'commercial.write', 'vehicles.read', 'vehicles.write', 'vehicles.private.read', 'vehicles.private.write',
        'settings.read', 'settings.write', 'moderation.read', 'moderation.write', 'health.read', 'privacy.read', 'privacy.write',
        'governance.read', 'governance.write', 'governance.audit',
    ];

    private const ROUTES = [
        'GET analytics/overview' => 'analytics.read',
        'GET console/governance/overview' => 'governance.read',
        'GET console/governance/operators' => 'governance.read',
        'GET console/governance/operators/{operator}/history' => 'governance.read',
        'PUT console/governance/operators/{operator}/policy' => 'governance.write',
        'GET console/governance/audit' => 'governance.audit',
        'GET privacy/requests/{deletion}/reviews' => 'privacy.read',
        'POST privacy/requests/{deletion}/review' => 'privacy.write',
        'GET analytics/drilldown' => 'analytics.read',
        'GET console/commercial/summary' => 'commercial.read',
        'GET console/commercial/subscriptions' => 'commercial.read',
        'GET console/commercial/charges' => 'commercial.read',
        'GET console/commercial/accounts' => 'commercial.read',
        'GET console/pending' => 'operations.read',
        'GET console/pending/history' => 'operations.read',
        'POST console/pending/review' => 'operations.write',
        'GET analytics/activation' => 'analytics.read',
        'GET health' => 'health.read',
        'GET privacy/requests' => 'privacy.read',
        'GET privacy/requests/{deletion}/preview' => 'privacy.read',
        'GET companies/{company}/360' => 'companies.read',
        'GET companies' => 'companies.read',
        'GET console/companies' => 'companies.read',
        'GET console/companies/{company}' => 'companies.read',
        'GET console/companies/{company}/users' => 'identities.read',
        'GET console/companies/{company}/vehicles' => 'vehicles.read',
        'GET console/companies/{company}/roles' => 'identities.read',
        'GET console/vehicles' => 'vehicles.read',
        'GET console/vehicles/{vehicle}/360' => 'vehicles.read',
        'DELETE console/vehicles/{vehicle}/access' => 'vehicles.private.read',
        'GET console/vehicles/{vehicle}/entries/{entry}/documents' => 'vehicles.private.read',
        'POST console/vehicles/{vehicle}/entries/{entry}/replace' => 'vehicles.private.write',
        'GET console/vehicles/{vehicle}/checklist' => 'vehicles.private.read',
        'GET console/vehicles/{vehicle}/notes' => 'vehicles.private.read',
        'GET console/vehicles/{vehicle}/fuel' => 'vehicles.private.read',
        'GET console/vehicles/{vehicle}/transfers' => 'vehicles.private.read',
        'POST console/vehicles/{vehicle}/access' => 'vehicles.private.read',
        'GET console/vehicles/{vehicle}/private' => 'vehicles.private.read',
        'GET console/vehicles/{vehicle}/entries' => 'vehicles.private.read',
        'GET console/vehicles/{vehicle}/cash' => 'vehicles.private.read',
        'GET console/vehicles/{vehicle}/evidence' => 'vehicles.private.read',
        'GET console/vehicles/{vehicle}/evidence/{evidence}/download' => 'vehicles.private.read',
        'GET console/vehicles/{vehicle}/societies' => 'vehicles.private.read',
        'GET console/vehicles/{vehicle}/movements' => 'vehicles.private.read',
        'GET console/vehicles/{vehicle}/tasks' => 'vehicles.private.read',
        'GET console/vehicles/{vehicle}/history' => 'vehicles.read',
        'GET console/vehicles/{vehicle}/audit' => 'vehicles.private.read',
        'PATCH console/vehicles/{vehicle}/profile' => 'vehicles.private.write',
        'POST console/vehicles/{vehicle}/entries/{entry}/void' => 'vehicles.private.write',
        'POST console/vehicles/{vehicle}/evidence/{evidence}/archive' => 'vehicles.private.write',
        'DELETE console/vehicles/{vehicle}' => 'vehicles.write',
        'GET console/companies/{company}/audit' => 'companies.read',
        'PATCH console/companies/{company}' => 'companies.write',
        'GET console/users' => 'identities.read',
        'GET console/users/{user}' => 'identities.read',
        'GET console/users/{user}/activity' => 'identities.read',
        'GET console/users/{user}/vehicles' => 'vehicles.read',
        'GET console/users/{user}/audit' => 'identities.read',
        'PATCH console/users/{user}' => 'identities.write',
        'PATCH console/users/{user}/memberships/{company}/role' => 'identities.write',
        'POST console/users/{user}/memberships/{company}/revoke' => 'identities.write',
        'POST console/users/{user}/revoke-sessions' => 'identities.write',
        'GET companies/{company}/billing' => 'commercial.read',
        'PUT companies/{company}/plan' => 'companies.write',
        'POST companies/{company}/billing/{subscription}/reconcile' => 'commercial.write',
        'GET users' => 'identities.read',
        'GET users/{user}/activity' => 'identities.read',
        'GET workspaces' => 'identities.read',
        'GET plans' => 'commercial.read',
        'GET plans/{plan}/impact' => 'commercial.read',
        'POST plans' => 'commercial.write',
        'PUT plans/{plan}' => 'commercial.write',
        'GET billing/native/recoveries' => 'commercial.read',
        'POST billing/native/recoveries/{recovery}/archive' => 'commercial.write',
        'GET billing/audit' => 'commercial.read',
        'GET billing/settings' => 'settings.read',
        'PUT billing/settings' => 'settings.write',
        'GET gateways' => 'settings.read',
        'PUT gateways/{environment}' => 'settings.write',
        'POST gateways/{environment}/test' => 'settings.write',
        'GET lookup/config' => 'commercial.read',
        'GET lookup/metrics' => 'commercial.read',
        'GET lookup/executive' => 'analytics.read',
        'GET lookup/audit' => 'commercial.read',
        'PUT lookup/providers/{provider}' => 'commercial.write',
        'POST lookup/providers/{provider}/balance' => 'commercial.write',
        'PUT lookup/products/{product}' => 'commercial.write',
        'PUT lookup/plans/{plan}/products/{product}' => 'commercial.write',
        'GET lookup/wallets/{tenant}' => 'commercial.read',
        'POST lookup/wallets/{tenant}/grant' => 'commercial.write',
        'GET vehicles' => 'vehicles.read',
        'GET vehicles/{vehicle}/image' => 'vehicles.private.read',
        'GET vehicles/{vehicle}/history' => 'vehicles.read',
        'DELETE vehicles/{vehicle}' => 'vehicles.write',
        'POST vehicles/{vehicle}/restore' => 'vehicles.write',
        'GET moderation/reports' => 'moderation.read',
        'POST moderation/reports/{report}/resolve' => 'moderation.write',
        'GET marketplace/listings' => 'moderation.read',
        'GET marketplace/overview' => 'moderation.read',
        'GET marketplace/listings/{listing}' => 'moderation.read',
        'GET marketplace/listings/{listing}/media/{media}' => 'moderation.read',
        'GET marketplace/contact-reports' => 'moderation.read',
        'POST marketplace/contact-reports/{report}/resolve' => 'moderation.write',
        'POST marketplace/listings/{listing}/review' => 'moderation.write',
        'GET marketplace/reports' => 'moderation.read',
        'POST marketplace/reports/{report}/resolve' => 'moderation.write',
    ];

    // Dependencies are explicit and never silently added to stored operator policies.
    public const DEPENDENCIES = [
        'operations.write' => ['operations.read'],
        'companies.write' => ['companies.read'],
        'identities.write' => ['identities.read'],
        'commercial.write' => ['commercial.read'],
        'vehicles.write' => ['vehicles.read'],
        'vehicles.private.read' => ['vehicles.read'],
        'vehicles.private.write' => ['vehicles.read', 'vehicles.private.read'],
        'settings.write' => ['settings.read'],
        'moderation.write' => ['moderation.read'],
        'privacy.write' => ['privacy.read'],
        'governance.write' => ['governance.read'],
        'governance.audit' => ['governance.read'],
    ];

    private const ROUTE_EXTRA = [
        'GET companies/{company}/360' => ['commercial.read', 'vehicles.read'],
        'GET companies/{company}/billing' => ['companies.read'],
        'PUT companies/{company}/plan' => ['commercial.read', 'commercial.write'],
    ];

    public static function routeKey(Request $request): ?string
    {
        $uri = $request->route()?->uri() ?? '';
        $prefix = 'api/v1/platform/';
        if (! str_starts_with($uri, $prefix)) {
            return null;
        }
        return ($request->isMethod('HEAD') ? 'GET' : $request->method()).' '.substr($uri, strlen($prefix));
    }

    public static function requiredScopes(string $route): array
    {
        $scope = self::ROUTES[$route] ?? null;
        if ($scope === null) return [];
        return array_values(array_unique([$scope, ...(self::DEPENDENCIES[$scope] ?? []), ...(self::ROUTE_EXTRA[$route] ?? [])]));
    }

    public static function hasDependencies(array $keys): bool
    {
        foreach ($keys as $scope) {
            if (array_diff(self::DEPENDENCIES[$scope] ?? [], $keys)) return false;
        }
        return true;
    }

    public static function restricted(int $user): bool
    {
        return DB::table('platform_operator_scopes')->where('user_id', $user)->exists();
    }

    public static function keys(int $user): array
    {
        $row = DB::table('platform_operator_scopes')->where('user_id', $user)->first();
        if (!$row) {
            return self::KEYS;
        }
        $keys = json_decode($row->scopes, true);

        return is_array($keys) && array_is_list($keys) && count(array_filter($keys, 'is_string')) === count($keys)
            ? array_values(array_intersect(self::KEYS, $keys)) : [];
    }

    public static function routeScope(Request $request): ?string
    {
        return self::ROUTES[self::routeKey($request) ?? ''] ?? null;
    }

    public static function allows(Request $request): bool
    {
        $required = self::requiredScopes(self::routeKey($request) ?? '');
        return $required !== [] && array_diff($required, self::keys((int) $request->user('api')->id)) === [];
    }
}
