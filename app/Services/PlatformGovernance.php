<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PlatformGovernance
{
    public const SOURCES = ['client', 'billing', 'policy', 'pending', 'marketplace', 'privacy'];

    public static function operators()
    {
        return DB::table('role_user as ru')->join('roles as r', 'r.id', '=', 'ru.role_id')
            ->join('users as u', 'u.id', '=', 'ru.user_id')->join('tenants as t', 't.id', '=', 'u.tenant_id')
            ->leftJoin('platform_operator_scopes as s', 's.user_id', '=', 'u.id')
            ->leftJoin('platform_mfa_credentials as m', 'm.user_id', '=', 'u.id')
            ->whereNull('r.tenant_id')->where('r.slug', 'platform_admin')
            ->select(['u.id', 'u.name', 'u.is_active', 'u.privacy_closed_at', 'u.auth_version', 't.is_active as tenant_active',
                's.user_id as restricted_id', 's.scopes', 'm.confirmed_at']);
    }

    public static function active(object $row): bool
    {
        return (bool) $row->is_active && (bool) $row->tenant_active && $row->privacy_closed_at === null;
    }

    public static function pack(object $row, int $actor, bool $writable): array
    {
        $restricted = $row->restricted_id !== null;
        $decoded = $restricted ? json_decode($row->scopes, true) : PlatformScopes::KEYS;
        $keys = is_array($decoded) && array_is_list($decoded) && count(array_filter($decoded, 'is_string')) === count($decoded)
            ? array_values(array_intersect(PlatformScopes::KEYS, $decoded)) : [];
        return [
            'id' => (int) $row->id, 'name' => $row->name, 'active' => self::active($row),
            'restricted' => $restricted, 'scopes' => $keys, 'mfa_enrolled' => $row->confirmed_at !== null,
            'scope_sha' => hash('sha256', json_encode([(int) $row->auth_version, $restricted, $keys], JSON_THROW_ON_ERROR)),
            'can_restrict' => $writable && (int) $row->id !== $actor && self::active($row),
        ];
    }

    public static function writable(int $actor): bool
    {
        return ! PlatformScopes::restricted($actor);
    }

    public static function change(Request $request, int $target, array $data): array
    {
        $actor = (int) $request->user('api')->id;
        abort_if($actor === $target || ! self::writable($actor), 403, 'Somente operador integral pode restringir outro operador.');
        $keys = array_values(array_intersect(PlatformScopes::KEYS, $data['scopes']));
        if (! PlatformScopes::hasDependencies($keys) || in_array('governance.write', $keys, true)) {
            throw ValidationException::withMessages(['scopes' => 'Inclua as dependências. A gestão de políticas não pode ser delegada pela console.']);
        }
        return DB::transaction(function () use ($request, $actor, $target, $data, $keys): array {
            DB::table('roles')->whereNull('tenant_id')->where('slug', 'platform_admin')->lockForUpdate()->firstOrFail();
            DB::table('users')->whereIn('id', [$actor, $target])->orderBy('id')->lockForUpdate()->get(['id']);
            $currentActor = self::operators()->where('u.id', $actor)->first();
            abort_unless($currentActor && self::active($currentActor) && self::writable($actor), 403);
            PlatformVehicleAccess::mfa($request);
            $row = self::operators()->where('u.id', $target)->first();
            abort_unless($row && self::active($row), 404);
            $before = self::pack($row, $actor, true);
            abort_unless(hash_equals($before['scope_sha'], $data['expected_sha']), 409, 'Política alterada. Atualize a ficha.');
            if ($before['restricted'] && $before['scopes'] === $keys) return $before;
            // The authenticated, distinct, active integral actor remains integral.
            DB::table('platform_operator_scopes')->updateOrInsert(['user_id' => $target], [
                'scopes' => json_encode($keys, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('users')->where('id', $target)->increment('auth_version');
            DB::table('platform_mfa_grants')->where('user_id', $target)->delete();
            DB::table('platform_vehicle_access')->where('actor_id', $target)->where('expires_at', '>', now())->update(['expires_at' => now()]);
            DB::table('platform_scope_events')->insert([
                'user_id' => $target, 'actor_id' => $actor, 'origin' => 'console',
                'before_scopes' => json_encode(['restricted' => $before['restricted'], 'keys' => $before['scopes']], JSON_THROW_ON_ERROR),
                'after_scopes' => json_encode(['restricted' => true, 'keys' => $keys], JSON_THROW_ON_ERROR),
                'reason' => trim($data['reason']), 'created_at' => now(),
            ]);
            return self::pack(self::operators()->where('u.id', $target)->firstOrFail(), $actor, true);
        }, 3);
    }

    public static function audit()
    {
        // A global event index, deliberately never selecting reasons or JSON payloads.
        $client = DB::table('platform_client_audits')->selectRaw("'client' as source, id as event_id, actor_id, resource, CAST(resource_id AS CHAR) as resource_id, action, created_at");
        $billing = DB::table('saas_billing_audits')->selectRaw("'billing' as source, id as event_id, actor_id, resource, CAST(resource_id AS CHAR) as resource_id, event as action, created_at");
        $policy = DB::table('platform_scope_events')->selectRaw("'policy' as source, id as event_id, actor_id, 'operator' as resource, CAST(user_id AS CHAR) as resource_id, 'policy_changed' as action, created_at");
        $pending = DB::table('platform_pending_review_events')->selectRaw("'pending' as source, id as event_id, actor_id, 'review' as resource, CAST(review_id AS CHAR) as resource_id, state as action, created_at");
        $market = DB::table('marketplace_listing_events')->whereIn('event_type', ['admin_approve', 'admin_reject', 'admin_suspend', 'admin_report_pause'])
            ->selectRaw("'marketplace' as source, id as event_id, actor_user_id as actor_id, 'listing' as resource, CAST(marketplace_listing_id AS CHAR) as resource_id, event_type as action, created_at");
        $privacy = DB::table('platform_privacy_reviews')->selectRaw("'privacy' as source, id as event_id, actor_id, 'privacy_request' as resource, CAST(deletion_id AS CHAR) as resource_id, decision as action, created_at");
        return DB::query()->fromSub($client->unionAll($billing)->unionAll($policy)->unionAll($pending)->unionAll($market)->unionAll($privacy), 'events');
    }
}
