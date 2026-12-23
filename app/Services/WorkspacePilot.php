<?php

namespace App\Services;

use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use App\Support\TenantRoles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Executable pilot for context-bound secondary JWTs. Not a production cutover.
 * Only explicitly listed routes can operate in secondary context.
 */
final class WorkspacePilot
{
    public const CUSTOM_ROLE_PREFIX = 'workspace_custom_';

    // Keep administrative delegation outside the custom-role pilot.
    public const CUSTOM_PERMISSION_KEYS = ['cases.manage', 'parties.manage', 'scenarios.manage', 'scenario_reviews.manage', 'packages.manage', 'repasse.manage', 'repasse.approve'];
    public static function enabled(): bool
    {
        return app()->environment(['local', 'testing']) && (bool) config('auth.workspace_pilot_enabled')
            && (bool) config('jwt.blacklist_enabled') && (bool) config('auth.require_workspace_membership');
    }

    public static function allowsRoute(Request $request): bool
    {
        return $request->routeIs(
            'api.v1.auth.me', 'api.v1.auth.access', 'api.v1.auth.logout', 'api.v1.auth.activation',
            'api.v1.auth.workspaces.index', 'api.v1.auth.workspaces.store', 'api.v1.auth.workspaces.switch',
            'api.v1.auth.workspaces.invitations', 'api.v1.auth.workspaces.invite', 'api.v1.auth.workspaces.accept',
            'api.v1.auth.workspaces.members', 'api.v1.auth.workspaces.revoke', 'api.v1.auth.workspaces.decline',
            'api.v1.auth.workspaces.cancel_invitation',
            'api.v1.auth.workspaces.role', 'api.v1.auth.workspaces.roles.index', 'api.v1.auth.workspaces.roles.store',
            'api.v1.cases.index', 'api.v1.cases.store', 'api.v1.cases.show', 'api.v1.cases.update',
            'api.v1.cases.finance.profile.purchase',
            'api.v1.cases.closeout.review', 'api.v1.cases.complete', 'api.v1.cases.sale.complete',
            'api.v1.vehicle.lookup.catalog', 'api.v1.vehicle.lookup.quote', 'api.v1.vehicle.lookup.plate',
            'api.v1.cases.finance.summary', 'api.v1.cases.finance.entries', 'api.v1.cases.finance.entries.show',
            'api.v1.cases.finance.entries.store', 'api.v1.cases.finance.categories',
            'api.v1.cases.finance.cash.index', 'api.v1.cases.finance.cash.store', 'api.v1.cases.finance.cash.reverse',
            'api.v1.cases.finance.cash.profile',
            'api.v1.operations.cash', 'api.v1.cases.finance.simulate',
            'api.v1.cases.finance.categories.store', 'api.v1.cases.finance.categories.update', 'api.v1.cases.finance.export',
            'api.v1.cases.evidence', 'api.v1.cases.evidence.store', 'api.v1.cases.evidence.download',
            'api.v1.billing.overview', 'api.v1.billing.history',
            'api.v1.billing.checkout', 'api.v1.billing.cancel',
            'api.v1.billing.native.catalog', 'api.v1.billing.native.prepare', 'api.v1.billing.native.verify', 'api.v1.billing.native.recovery',
            'api.v1.operations.vehicles', 'api.v1.operations.dashboard', 'api.v1.operations.expense_categories', 'api.v1.operations.native_bi', 'api.v1.operations.native_bi.export',
            'api.v1.parties.index', 'api.v1.parties.show', 'api.v1.parties.store', 'api.v1.parties.update', 'api.v1.parties.status',
            'api.v1.parties.links.index', 'api.v1.parties.links.store', 'api.v1.parties.links.update', 'api.v1.parties.events',
            'api.v1.cases.parties.attach', 'api.v1.cases.parties.detach',
            'api.v1.cases.partnerships.index',
            'api.v1.cases.events',
            'api.v1.cases.fuel.index', 'api.v1.cases.fuel.update',
            'api.v1.operations.assignees', 'api.v1.operations.tasks', 'api.v1.operations.task',
            'api.v1.cases.checklists.index',
            'api.v1.cases.checklists.store',
            'api.v1.cases.checklists.show',
            'api.v1.cases.checklists.update',
            'api.v1.cases.checklists.items.update',
            'api.v1.operations.calendar.index',
            'api.v1.operations.calendar.store',
            'api.v1.operations.calendar.show',
            'api.v1.operations.calendar.update',
            'api.v1.operations.calendar.attachments',
            'api.v1.operations.calendar.attach',
            'api.v1.cases.tasks',
            'api.v1.cases.checklist',
            'api.v1.cases.notes',
            'api.v1.cases.tasks.store', 'api.v1.cases.tasks.update',
            'api.v1.cases.checklist.store', 'api.v1.cases.checklist.update',
            'api.v1.cases.notes.store',
            'api.v1.cases.finance.entries.documents.attach',
            'api.v1.cases.finance.entries.documents.detach',
            'api.v1.cases.finance.entries.documents.download',
            'api.v1.cases.finance.entries.events',
            'api.v1.cases.finance.report',
            'api.v1.cases.finance.entries.void',
            'api.v1.cases.finance.entries.realize',
            'api.v1.cases.finance.entries.replace',
            'api.v1.cases.evidence.update',
            'api.v1.cases.evidence.archive',
            'api.v1.cases.evidence.replace',
            'api.v1.marketplace.mine', 'api.v1.marketplace.store', 'api.v1.marketplace.show',
            'api.v1.marketplace.update', 'api.v1.marketplace.media.attach',
            'api.v1.marketplace.media.detach', 'api.v1.marketplace.submit',
            'api.v1.marketplace.withdraw', 'api.v1.marketplace.pause',
            'api.v1.marketplace.public.report',
        );
    }

    public static function hasSecondary(int $userId, int $primary): bool
    {
        return DB::table('workspace_memberships')->where('user_id', $userId)
            ->where('tenant_id', '!=', $primary)->where('state', 'active')->whereNull('revoked_at')->exists();
    }

    public static function isOperator(User $user): bool
    {
        return DB::table('role_user as ru')->join('roles as r', 'r.id', '=', 'ru.role_id')
            ->where('ru.user_id', $user->id)->whereNull('r.tenant_id')->where('r.slug', 'platform_admin')->exists();
    }

    public static function allowsSession(User $user, int $tenantId, mixed $version): bool
    {
        $primary = (int) $user->tenant_id;
        // Identity suspension/closure remains global. An inactive origin
        // company must not invalidate an independently granted secondary link.
        if (! $user->is_active || $user->privacy_closed_at !== null || $tenantId <= 0) {
            return false;
        }
        // A personal wallet is private even when the pilot flag is subsequently disabled.
        if (DB::table('workspace_profiles')->where('tenant_id',$tenantId)->where('kind','personal')->where(fn($q)=>$q->whereNull('owner_user_id')->orWhere('owner_user_id','!=',$user->id))->exists()) return false;
        if ($primary === $tenantId) {
            return WorkspaceMembershipRegistry::allowsPrimary($user, $primary)
                && Tenant::query()->whereKey($primary)->where('is_active', true)->exists();
        }
        if (! self::enabled() || self::isOperator($user) || $user->email_verified_at === null || ! is_int($version)) {
            return false;
        }

        if ($version < 1 || self::invalidSecondaryRoleLinks($tenantId,(int)$user->id)->exists() || DB::table('workspace_membership_roles')->where('tenant_id',$tenantId)->where('user_id',$user->id)->count()!==1) return false;
        return DB::table('workspace_memberships as m')->join('tenants as t', 't.id', '=', 'm.tenant_id')
            ->where('m.user_id', $user->id)->where('m.tenant_id', $tenantId)
            ->where('m.state', 'active')->whereNull('m.revoked_at')->where('m.context_version', $version)
            ->where('t.is_active', true)->whereExists(function ($q): void {
                $q->selectRaw('1')->from('workspace_membership_roles as wr')
                    ->join('roles as r', 'r.id', '=', 'wr.role_id')
                    ->whereColumn('wr.user_id', 'm.user_id')->whereColumn('wr.tenant_id', 'm.tenant_id')
                    ->whereColumn('r.tenant_id', 'm.tenant_id')->where(function ($roles): void {
                        $roles->whereIn('r.slug', ['tenant_admin', 'tenant_user'])
                            ->orWhereRaw('SUBSTR(r.slug, 1, 17) = ?', [self::CUSTOM_ROLE_PREFIX]);
                    });
            })->exists();
    }

    /** Shared fail-closed rule for session authorization and count-only diagnostics. */
    public static function invalidSecondaryRoleLinks(?int $tenant=null,?int $user=null) {
        return DB::table('workspace_membership_roles as wr')->leftJoin('roles as r','r.id','=','wr.role_id')
            ->when($tenant!==null,fn($q)=>$q->where('wr.tenant_id',$tenant))
            ->when($user!==null,fn($q)=>$q->where('wr.user_id',$user))
            ->where(function($q){
                $q->whereNull('r.id')->orWhereNull('r.tenant_id')->orWhereColumn('r.tenant_id','!=','wr.tenant_id')
                    ->orWhere(fn($role)=>$role->whereNotIn('r.slug',['tenant_admin','tenant_user'])->whereRaw('SUBSTR(r.slug, 1, 17) != ?', [self::CUSTOM_ROLE_PREFIX]))
                    ->orWhere(fn($role)=>$role->whereRaw('SUBSTR(r.slug, 1, 17) = ?', [self::CUSTOM_ROLE_PREFIX])->whereExists(fn($p)=>$p->selectRaw('1')->from('permission_role as pr')->join('permissions as p','p.id','=','pr.permission_id')->whereColumn('pr.role_id','r.id')->whereNotIn('p.key',self::CUSTOM_PERMISSION_KEYS)));
            });
    }

    /**
     * Deterministic server-side login context: original company when valid,
     * otherwise an already authorized personal wallet, then another valid link.
     * Never accept a tenant from login input or provision a grant as fallback.
     */
    public static function loginClaims(User $user): ?array
    {
        $primary = (int) $user->tenant_id;
        if (self::allowsSession($user, $primary, null)) {
            return ['av' => (int) $user->auth_version, 'tid' => $primary];
        }
        if (! self::enabled() || ! $user->is_active || $user->privacy_closed_at !== null
            || $user->email_verified_at === null || self::isOperator($user)) return null;

        $links = DB::table('workspace_memberships as m')->join('tenants as t', 't.id', '=', 'm.tenant_id')
            ->leftJoin('workspace_profiles as p', 'p.tenant_id', '=', 'm.tenant_id')
            ->where('m.user_id', $user->id)->where('m.tenant_id', '!=', $primary)
            ->where('m.state', 'active')->whereNull('m.revoked_at')->where('t.is_active', true)
            ->orderByRaw("CASE WHEN p.kind = 'personal' AND p.owner_user_id = m.user_id THEN 0 ELSE 1 END")
            ->orderBy('m.tenant_id')->get(['m.tenant_id', 'm.context_version']);
        foreach ($links as $link) {
            $tenant = (int) $link->tenant_id;
            $version = (int) $link->context_version;
            if (self::allowsSession($user, $tenant, $version)) {
                return ['av' => (int) $user->auth_version, 'tid' => $tenant, 'wsv' => $version];
            }
        }

        return null;
    }

    public function assertEnabled(User $user): void
    {
        abort_unless(self::enabled() && ! self::isOperator($user), 404);
        abort_unless($user->email_verified_at !== null, 403, 'Confirme seu e-mail.');
    }

    /**
     * Revalidate the signed request context while holding the same membership
     * row lock as revoke/changeRole. The caller must own a DB transaction.
     * Never infer the workspace version from the current row or client input.
     */
    public static function guardSecondaryWrite(User $actor, ?string $permission = null): void
    {
        $tenant = TenantContext::current();
        if ($tenant === null || $tenant === (int) $actor->tenant_id) return;

        abort_unless(DB::transactionLevel() > 0, 500);
        $identity = User::withoutGlobalScope('tenant')->whereKey($actor->id)->lockForUpdate()->first();
        $membership = DB::table('workspace_memberships')->where('user_id', $actor->id)
            ->where('tenant_id', $tenant)->lockForUpdate()->first();
        $authVersion = request()->attributes->get('verified_auth_version');
        $workspaceVersion = request()->attributes->get('verified_workspace_version');
        abort_unless($identity && $membership && is_int($authVersion) && is_int($workspaceVersion)
            && $authVersion === (int) $identity->auth_version
            && $workspaceVersion === (int) $membership->context_version
            && self::allowsSession($identity, $tenant, $workspaceVersion), 401,
            'Sessão do espaço inválida ou revogada.');
        if ($permission !== null) abort_unless($identity->hasPermission($permission), 403, 'Permissão do espaço indisponível.');
    }

    private function lockedIdentity(User $actor): User
    {
        $user = User::withoutGlobalScope('tenant')->whereKey($actor->id)->lockForUpdate()->firstOrFail();
        $expectedVersion = TenantContext::current() === null ? (int) $actor->auth_version : request()->attributes->get('verified_auth_version');
        abort_unless($user->is_active && $user->privacy_closed_at === null
            && is_int($expectedVersion) && (int) $user->auth_version === $expectedVersion, 401);
        $this->assertEnabled($user);
        $current = TenantContext::current() ?? (int) $user->tenant_id;
        if ($current === (int) $user->tenant_id) {
            abort_unless(self::allowsSession($user, $current, null), 401);
        } else {
            self::guardSecondaryWrite($user);
        }
        return $user;
    }

    /** Called only for newly self-provisioned accounts, never infer legacy ownership. */
    public static function classifyNewPrimary(User $user, bool $personal): void
    {
        if (! self::enabled()) return;
        DB::table('workspace_profiles')->insert([
            'tenant_id' => $user->tenant_id, 'owner_user_id' => $user->id,
            'kind' => $personal ? 'personal' : 'company',
            'personal_owner_id' => $personal ? $user->id : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** First verified access after a new company registration provisions its personal wallet. */
    public function ensurePersonalForNewOwner(User $user): void
    {
        if (! self::enabled() || self::isOperator($user) || $user->email_verified_at === null) return;
        if (! DB::table('workspace_profiles')->where('tenant_id', $user->tenant_id)
            ->where('owner_user_id', $user->id)->where('kind', 'company')->exists()) return;
        if (! DB::table('workspace_profiles')->where('personal_owner_id', $user->id)->exists()) {
            $this->create($user, ['kind' => 'personal', 'request_key' => (string) Str::uuid()]);
        }
    }

    public function create(User $actor, array $data): int
    {
        $this->assertEnabled($actor);
        return DB::transaction(function () use ($actor, $data): int {
            $user = $this->lockedIdentity($actor);
            $personal = $data['kind'] === 'personal';
            if (! $personal && mb_strlen(trim($data['name'])) < 2) {
                throw ValidationException::withMessages(['name' => 'Informe o nome da empresa.']);
            }
            $existing = DB::table('workspace_profiles')->where('owner_user_id', $user->id)
                ->where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_if($existing->kind !== $data['kind'], 409, 'Chave de criação já utilizada.');
                if (! $personal) {
                    abort_if(DB::table('tenants')->where('id', $existing->tenant_id)->value('name') !== trim($data['name']), 409, 'Chave de criação já utilizada.');
                }
                return (int) $existing->tenant_id;
            }
            if ($personal) {
                $wallet = DB::table('workspace_profiles')->where('personal_owner_id', $user->id)->value('tenant_id');
                if ($wallet) return (int) $wallet;
            }
            // Local pilot protection, not a commercial plan or final product quota.
            abort_if(DB::table('workspace_profiles')->where('owner_user_id', $user->id)->count() >= 10, 409, 'Limite de espaços do piloto.');
            $name = $personal ? Str::limit('Carteira pessoal — '.$user->name, 180, '') : trim($data['name']);
            $tenant = Tenant::query()->create([
                'name' => $name, 'slug' => 'workspace-'.Str::uuid(), 'is_active' => true,
            ]);
            $id = (int) $tenant->id;
            $roles = TenantRoles::provision($id);
            $now = now();
            DB::table('workspace_profiles')->insert([
                'tenant_id' => $id, 'owner_user_id' => $user->id, 'kind' => $data['kind'],
                'personal_owner_id' => $personal ? $user->id : null, 'request_key' => $data['request_key'],
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->grant($user, $id, (int) $roles['tenant_admin']->id, 'pilot_owner');
            app(FinanceCategoryCatalog::class)->ensureForTenant($id, (int) $user->id);
            $this->audit($id, (int) $user->id, (int) $user->id, 'workspace_pilot_created');
            return $id;
        }, 3);
    }

    private function grant(User $user, int $tenantId, int $roleId, string $origin, ?int $reactivationVersion = null): void
    {
        abort_if((int) $user->tenant_id === $tenantId, 409, 'Vínculo primário existente.');
        abort_unless(DB::table('roles')->where('id', $roleId)->where('tenant_id', $tenantId)
            ->whereIn('slug', ['tenant_admin', 'tenant_user'])->exists(), 403);
        $membership = DB::table('workspace_memberships')->where('user_id', $user->id)
            ->where('tenant_id', $tenantId)->lockForUpdate()->first();
        $now = now();
        if ($membership) {
            abort_unless($origin === 'pilot_invitation' && $membership->origin === 'pilot_invitation'
                && $membership->state === 'revoked' && $membership->revoked_at !== null
                && $reactivationVersion === (int) $membership->context_version, 409, 'Vínculo indisponível para este convite.');
            // Never restore the former administrative or custom role. Existing audit events remain intact.
            DB::table('workspace_membership_roles')->where('user_id', $user->id)->where('tenant_id', $tenantId)->delete();
            DB::table('workspace_membership_roles')->insert(['user_id' => $user->id, 'tenant_id' => $tenantId, 'role_id' => $roleId]);
            DB::table('workspace_memberships')->where('id', $membership->id)->update([
                'state' => 'active', 'revoked_at' => null, 'context_version' => DB::raw('context_version + 1'), 'updated_at' => $now,
            ]);
            return;
        }
        abort_if($reactivationVersion !== null, 409, 'Vínculo indisponível para este convite.');
        DB::table('workspace_memberships')->insert([
            'user_id' => $user->id, 'tenant_id' => $tenantId, 'state' => 'active',
            'origin' => $origin, 'context_version' => 1, 'joined_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('workspace_membership_roles')->insert([
            'user_id' => $user->id, 'tenant_id' => $tenantId, 'role_id' => $roleId,
        ]);
    }

    /** Explicit membership check; never changes the global users scope. */
    public static function activeMember(int $tenant, int $userId): bool
    {
        if (! self::enabled()) return false;
        $user = User::withoutGlobalScope('tenant')->whereKey($userId)->first();
        if (! $user) return false;
        $version = DB::table('workspace_memberships')->where('user_id', $userId)
            ->where('tenant_id', $tenant)->where('state', 'active')->whereNull('revoked_at')->value('context_version');
        return $version !== null && self::allowsSession($user, $tenant, (int) $version);
    }

    /** Check an active identity and its effective role in the verified workspace. */
    public static function memberHasPermission(int $tenant, int $userId, string $permission): bool
    {
        if ($tenant !== TenantContext::requireId() || ! self::activeMember($tenant, $userId)) {
            return false;
        }
        $user = User::withoutGlobalScope('tenant')->find($userId);
        return $user !== null && $user->hasPermission($permission);
    }

    public function contexts(User $user): array
    {
        $this->assertEnabled($user);
        return DB::table('workspace_memberships as m')->join('tenants as t', 't.id', '=', 'm.tenant_id')
            ->leftJoin('workspace_profiles as p', 'p.tenant_id', '=', 't.id')
            ->where('m.user_id', $user->id)->where('m.state', 'active')->whereNull('m.revoked_at')
            ->where('t.is_active', true)->orderBy('t.id')
            ->get(['t.id', 't.name', 't.slug', 'm.id as membership_id', 'm.context_version', 'p.kind'])
            ->filter(fn ($m) => self::allowsSession($user, (int) $m->id, (int) $m->context_version))
            ->map(function ($m) use ($user): array {
                $id = (int) $m->id;
                $primary = $id === (int) $user->tenant_id;
                $roles = DB::table(($primary ? 'role_user' : 'workspace_membership_roles').' as rlink')
                    ->join('roles as r', 'r.id', '=', 'rlink.role_id')->where('rlink.user_id', $user->id)
                    ->where('r.tenant_id', $id);
                if (! $primary) $roles->where('rlink.tenant_id', $id);
                return [
                    'id' => $id, 'name' => $m->name, 'slug' => $m->slug,
                    'kind' => $m->kind ?? 'legacy', 'membership_id' => (int) $m->membership_id,
                    'roles' => $roles->pluck('r.slug')->all(), 'current' => $id === TenantContext::requireId(),
                    'primary' => $primary,
                ];
            })->values()->all();
    }

    public function switchClaims(User $actor, int $target): array
    {
        $this->assertEnabled($actor);
        return DB::transaction(function () use ($actor, $target): array {
            $user = $this->lockedIdentity($actor);
            $row = DB::table('workspace_memberships')->where('user_id', $user->id)
                ->where('tenant_id', $target)->where('state', 'active')->whereNull('revoked_at')->lockForUpdate()->first();
            abort_unless($row && self::allowsSession($user, $target, (int) $row->context_version), 404);
            $this->audit($target, (int) $user->id, (int) $user->id, 'workspace_pilot_switched');
            return ['av' => (int) $user->auth_version, 'tid' => $target, 'wsv' => (int) $row->context_version];
        }, 3);
    }

    public function canManage(User $user, int $tenant): bool
    {
        try { $this->assertManager($user, $tenant); return true; }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { return false; }
    }

    private function assertManager(User $user, int $tenant): void
    {
        abort_unless($tenant === TenantContext::requireId(), 403);
        $this->assertEnabled($user);
        $profile = DB::table('workspace_profiles')->where('tenant_id', $tenant)->first();
        abort_if($profile?->kind === 'personal', 403, 'Carteira pessoal não recebe membros no piloto.');
        if ($profile) {
            abort_unless((int) $profile->owner_user_id === (int) $user->id
                && $user->roles()->where('roles.tenant_id', $tenant)->where('slug', 'tenant_admin')->exists()
                && $user->hasPermission('users.manage'), 403);
        } else {
            abort_unless((int) $user->tenant_id === $tenant && $user->roles()->where('roles.tenant_id', $tenant)
                ->where('slug', 'tenant_admin')->exists() && $user->hasPermission('users.manage'), 403);
        }
    }

    public function invite(User $actor, string $email): void
    {
        $tenant = TenantContext::requireId();
        $this->assertManager($actor, $tenant);
        $email = Str::lower(trim($email));
        $hash = hash('sha256', $email);
        $workspaceName = DB::transaction(function () use ($actor, $email, $hash, $tenant): ?string {
            $user = $this->lockedIdentity($actor);
            $this->assertManager($user, $tenant);
            // Serialize invitation issuance across managers of the same tenant.
            abort_unless(Tenant::query()->whereKey($tenant)->where('is_active', true)->lockForUpdate()->first(), 403);
            $recipient = User::withoutGlobalScope('tenant')->where('email', $email)->first();
            $membership = $recipient ? DB::table('workspace_memberships')->where('user_id', $recipient->id)
                ->where('tenant_id', $tenant)->lockForUpdate()->first() : null;
            $reactivationVersion = null;
            if ($membership && $membership->origin === 'pilot_invitation' && $membership->state === 'revoked'
                && $membership->revoked_at !== null && (int) $recipient->tenant_id !== $tenant) {
                $reactivationVersion = (int) $membership->context_version;
            }
            // Same HTTP response for every address; never create an identity or grant access here.
            if ($recipient && (! $recipient->is_active || $recipient->privacy_closed_at !== null
                || $recipient->id === $user->id || self::isOperator($recipient)
                || ($membership && $reactivationVersion === null))) {
                return null;
            }
            $now = now();
            $pending = DB::table('workspace_member_invitations')->where('tenant_id', $tenant)
                ->where('email_hash', $hash)->where('state', 'pending')->lockForUpdate()->get();
            foreach ($pending as $row) {
                if ($now->lt(\Illuminate\Support\Carbon::parse($row->expires_at))
                    && ($row->reactivation_version === null ? null : (int) $row->reactivation_version) === $reactivationVersion
                    && ($row->recipient_id === null || (int) $row->recipient_id === (int) $recipient?->id)) {
                    if ($now->lt(\Illuminate\Support\Carbon::parse($row->updated_at)->addMinutes(5))) return null;
                    DB::table('workspace_member_invitations')->where('id', $row->id)->update(['updated_at' => $now]);
                    $this->audit($tenant, (int) ($recipient?->id ?? $user->id), (int) $user->id, 'workspace_pilot_invite_resent');
                    return (string) DB::table('tenants')->where('id', $tenant)->value('name');
                }
                DB::table('workspace_member_invitations')->where('id', $row->id)->update([
                    'state' => 'cancelled', 'resolved_at' => $now, 'resolved_by_id' => $user->id, 'updated_at' => $now,
                ]);
            }
            // Each new consent has a distinct ID. Resolved invitation IDs never become valid again.
            DB::table('workspace_member_invitations')->insert([
                'tenant_id' => $tenant, 'recipient_id' => $recipient?->id,
                'external_email_key' => $recipient ? null : $hash, 'issuer_id' => $user->id,
                'email_hash' => $hash, 'state' => 'pending', 'reactivation_version' => $reactivationVersion,
                'expires_at' => $now->copy()->addDays(7), 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit($tenant, (int) ($recipient?->id ?? $user->id), (int) $user->id,
                $recipient ? 'workspace_pilot_invited' : 'workspace_pilot_external_invited');
            return (string) DB::table('tenants')->where('id', $tenant)->value('name');
        }, 3);

        if ($workspaceName !== null) {
            // Delivery is best effort after the grant-free invitation is persisted.
            // Do not reveal account existence or expose addresses in error logs.
            try {
                \Illuminate\Support\Facades\Notification::route('mail', $email)
                    ->notify(new \App\Notifications\WorkspaceInvitationNotification($workspaceName));
            } catch (\Throwable) {
                \Illuminate\Support\Facades\Log::warning('workspace_invitation_delivery_failed', ['tenant_id' => $tenant]);
            }
        }
    }

    /** Cancel pending invitations without disclosing identity existence or retaining raw email. */
    public function cancelInvitation(User $actor, string $email): void
    {
        $tenant = TenantContext::requireId();
        $this->assertManager($actor, $tenant);
        $hash = hash('sha256', Str::lower(trim($email)));
        DB::transaction(function () use ($actor, $tenant, $hash): void {
            $user = $this->lockedIdentity($actor);
            $this->assertManager($user, $tenant);
            $pending = DB::table('workspace_member_invitations')->where('tenant_id', $tenant)
                ->where('email_hash', $hash)->where('state', 'pending')->lockForUpdate()->get();
            foreach ($pending as $row) {
                DB::table('workspace_member_invitations')->where('id', $row->id)->update([
                    'state' => 'cancelled', 'resolved_at' => now(),
                    'resolved_by_id' => $user->id, 'updated_at' => now(),
                ]);
                $this->audit($tenant, (int) ($row->recipient_id ?? $user->id), (int) $user->id, 'workspace_invitation_cancelled');
            }
        }, 3);
    }

    public function invitations(User $actor): array
    {
        $this->assertEnabled($actor);
        return DB::table('workspace_member_invitations as i')->join('tenants as t', 't.id', '=', 'i.tenant_id')
            ->where(fn ($q) => $q->where('i.recipient_id', $actor->id)->orWhereNull('i.recipient_id'))
            ->where('i.state', 'pending')->where('i.expires_at', '>', now())
            ->whereNotExists(function ($q) use ($actor): void {
                $q->selectRaw('1')->from('workspace_memberships as m')->where('m.user_id', $actor->id)
                    ->whereColumn('m.tenant_id', 'i.tenant_id')->where(function ($blocked): void {
                        $blocked->where('m.state', '!=', 'revoked')->orWhereNull('m.revoked_at')
                            ->orWhere('m.origin', '!=', 'pilot_invitation')->orWhereNull('i.reactivation_version')
                            ->orWhereColumn('m.context_version', '!=', 'i.reactivation_version');
                    });
            })
            ->where('i.email_hash', hash('sha256', Str::lower(trim($actor->email))))->where('t.is_active', true)
            ->orderByDesc('i.id')->get(['i.id', 'i.tenant_id', 't.name as workspace_name', 'i.expires_at', 'i.reactivation_version'])
            ->map(fn ($i) => ['id' => (int) $i->id, 'tenant_id' => (int) $i->tenant_id, 'workspace_name' => $i->workspace_name,
                'expires_at' => $i->expires_at, 'rejoining' => $i->reactivation_version !== null])->all();
    }

    public function accept(User $actor, int $invitationId): void
    {
        $this->assertEnabled($actor);
        DB::transaction(function () use ($actor, $invitationId): void {
            $user = $this->lockedIdentity($actor);
            $invite = DB::table('workspace_member_invitations')->where('id', $invitationId)
                ->where(fn ($q) => $q->where('recipient_id', $user->id)->orWhereNull('recipient_id'))
                ->lockForUpdate()->firstOrFail();
            $tenant = (int) $invite->tenant_id;
            abort_unless($invite->state === 'pending' && now()->lt(\Illuminate\Support\Carbon::parse($invite->expires_at))
                && hash_equals($invite->email_hash, hash('sha256', Str::lower(trim($user->email))))
                && Tenant::query()->whereKey($tenant)->where('is_active', true)->exists(), 404);
            $issuer = User::withoutGlobalScope('tenant')->whereKey($invite->issuer_id)->lockForUpdate()->firstOrFail();
            $profile = DB::table('workspace_profiles')->where('tenant_id', $tenant)->first();
            $issuerMembership = DB::table('workspace_memberships')->where('user_id', $issuer->id)
                ->where('tenant_id', $tenant)->lockForUpdate()->first();
            $issuerRole = (int) $issuer->tenant_id === $tenant
                ? DB::table('role_user as ru')->join('roles as r', 'r.id', '=', 'ru.role_id')->where('ru.user_id', $issuer->id)
                : DB::table('workspace_membership_roles as ru')->join('roles as r', 'r.id', '=', 'ru.role_id')
                    ->where('ru.user_id', $issuer->id)->where('ru.tenant_id', $tenant);
            abort_unless($issuerMembership && self::allowsSession($issuer, $tenant, (int) $issuerMembership->context_version)
                && $issuerRole->where('r.tenant_id', $tenant)->where('r.slug', 'tenant_admin')->exists()
                && (! $profile || ($profile->kind === 'company' && (int) $profile->owner_user_id === (int) $issuer->id)), 404);
            $role = \App\Models\Role::withoutGlobalScope('tenant')->where('tenant_id', $tenant)->where('slug', 'tenant_user')->lockForUpdate()->firstOrFail();
            // Re-check the actual issuer's permissions in the invitation's tenant,
            // not the recipient's currently selected space.
            $issuerRoleIds = ((int) $issuer->tenant_id === $tenant
                ? DB::table('role_user')->where('user_id', $issuer->id)
                : DB::table('workspace_membership_roles')->where('tenant_id', $tenant)->where('user_id', $issuer->id))
                ->pluck('role_id');
            $allowed = DB::table('permission_role as pr')->join('roles as r', 'r.id', '=', 'pr.role_id')
                ->join('permissions as p', 'p.id', '=', 'pr.permission_id')->where('r.tenant_id', $tenant)
                ->whereIn('pr.role_id', $issuerRoleIds)->pluck('p.key')->all();
            abort_unless(in_array('users.manage', $allowed, true) && $role->permissions()->pluck('key')->diff($allowed)->isEmpty(), 404);
            $this->grant($user, $tenant, (int) $role->id, 'pilot_invitation',
                $invite->reactivation_version === null ? null : (int) $invite->reactivation_version);
            DB::table('workspace_member_invitations')->where('id', $invite->id)->update([
                'state' => 'accepted', 'resolved_by_id' => $user->id, 'resolved_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit($tenant, (int) $user->id, (int) $issuer->id, $invite->reactivation_version === null ? 'workspace_pilot_accepted' : 'workspace_pilot_reactivated');
        }, 3);
    }

    public function decline(User $actor, int $id): void
    {
        $this->assertEnabled($actor);
        DB::transaction(function () use ($actor, $id): void {
            $user = $this->lockedIdentity($actor);
            $invite = DB::table('workspace_member_invitations')->where('id', $id)
                ->where(fn ($q) => $q->where('recipient_id', $user->id)->orWhereNull('recipient_id'))
                ->where('state', 'pending')->where('expires_at', '>', now())
                ->where('email_hash', hash('sha256', Str::lower(trim($user->email))))->lockForUpdate()->firstOrFail();
            DB::table('workspace_member_invitations')->where('id', $id)->update([
                'state' => 'declined', 'resolved_by_id' => $user->id, 'resolved_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit((int) $invite->tenant_id, (int) $user->id, (int) $user->id, 'workspace_pilot_declined');
        }, 3);
    }

    /** Immutable role definitions: changes require a new role and explicit reassignment. */
    public function roleCatalog(User $actor): array
    {
        $tenant = TenantContext::requireId();
        $this->assertManager($actor, $tenant);
        abort_unless($actor->hasPermission('roles.manage'), 403);
        $allowed = $actor->grantedPermissions();
        $roles = \App\Models\Role::query()->where('tenant_id', $tenant)
            ->where(function ($q): void {
                $q->whereIn('slug', ['tenant_admin', 'tenant_user'])
                    ->orWhereRaw('SUBSTR(slug, 1, 17) = ?', [self::CUSTOM_ROLE_PREFIX]);
            })->with('permissions:id,key')->orderBy('name')->get()
            ->filter(fn ($role) => $role->permissions->pluck('key')->diff($allowed)->isEmpty())
            ->map(fn ($role) => ['slug' => $role->slug, 'name' => $role->name,
                'permissions' => $role->permissions->pluck('key')->values()->all()])->values()->all();
        $permissions = \App\Models\Permission::query()
            ->whereIn('key', array_values(array_intersect($allowed, self::CUSTOM_PERMISSION_KEYS)))
            ->orderBy('key')->get(['key', 'description'])->all();
        return ['data' => $roles, 'permissions' => $permissions];
    }

    public function createCustomRole(User $actor, string $name, array $permissions): array
    {
        $tenant = TenantContext::requireId();
        return DB::transaction(function () use ($actor, $tenant, $name, $permissions): array {
            $user = $this->lockedIdentity($actor);
            $this->assertManager($user, $tenant);
            abort_unless($user->hasPermission('roles.manage'), 403);
            $keys = array_values(array_unique($permissions));
            if (mb_strlen(trim($name)) < 2 || array_diff($keys, self::CUSTOM_PERMISSION_KEYS) ||
                array_diff($keys, $user->grantedPermissions())) {
                throw ValidationException::withMessages(['permissions' => 'Nome ou permissões não autorizados.']);
            }
            $ids = \App\Models\Permission::query()->whereIn('key', $keys)->pluck('id')->all();
            abort_unless(count($ids) === count($keys), 422);
            // Only server-generated slugs; no user-controlled global or built-in role.
            $role = \App\Models\Role::query()->create(['tenant_id' => $tenant,
                'slug' => self::CUSTOM_ROLE_PREFIX.str_replace('-', '', (string) Str::uuid()),
                'name' => trim($name)]);
            $role->permissions()->sync($ids);
            $this->audit($tenant, (int) $user->id, (int) $user->id, 'workspace_pilot_custom_role_created');
            return ['slug' => $role->slug, 'name' => $role->name, 'permissions' => $keys];
        }, 3);
    }

    /** Role changes for invited members, never for the owner or primary roles. */
    public function changeRole(User $actor, int $membershipId, string $slug): void
    {
        $tenant = TenantContext::requireId();
        DB::transaction(function () use ($actor, $membershipId, $slug, $tenant): void {
            $user = $this->lockedIdentity($actor);
            $this->assertManager($user, $tenant);
            abort_unless($user->hasPermission('roles.manage'), 403);
            $m = DB::table('workspace_memberships')->where('tenant_id', $tenant)->where('id', $membershipId)
                ->where('state', 'active')->whereNull('revoked_at')->lockForUpdate()->firstOrFail();
            abort_unless($m->origin === 'pilot_invitation' && (int) $m->user_id !== (int) $user->id, 403);
            $role = \App\Models\Role::query()->where('tenant_id', $tenant)->where('slug', $slug)
                ->where(function ($q): void {
                    $q->whereIn('slug', ['tenant_admin', 'tenant_user'])
                        ->orWhereRaw('SUBSTR(slug, 1, 17) = ?', [self::CUSTOM_ROLE_PREFIX]);
                })->lockForUpdate()->firstOrFail();
            abort_unless($role->permissions()->pluck('key')->diff($user->grantedPermissions())->isEmpty(), 403);
            if (str_starts_with($role->slug, self::CUSTOM_ROLE_PREFIX)) {
                abort_unless($role->permissions()->pluck('key')->diff(self::CUSTOM_PERMISSION_KEYS)->isEmpty(), 403);
            }
            $links = DB::table('workspace_membership_roles')->where('tenant_id', $tenant)->where('user_id', $m->user_id);
            $currentRoleIds = (clone $links)->pluck('role_id');
            abort_if(DB::table('permission_role as pr')->join('permissions as p', 'p.id', '=', 'pr.permission_id')
                ->whereIn('pr.role_id', $currentRoleIds)->whereNotIn('p.key', $user->grantedPermissions())->exists(), 403);
            if ((clone $links)->pluck('role_id')->map(fn ($id) => (int) $id)->all() === [(int) $role->id]) return;
            $links->delete();
            DB::table('workspace_membership_roles')->insert(['tenant_id' => $tenant, 'user_id' => $m->user_id, 'role_id' => $role->id]);
            DB::table('workspace_memberships')->where('id', $m->id)->update([
                'context_version' => DB::raw('context_version + 1'), 'updated_at' => now(),
            ]);
            $this->audit($tenant, (int) $m->user_id, (int) $user->id, 'workspace_pilot_role_changed');
        }, 3);
    }

    public function members(User $actor): array
    {
        $tenant = TenantContext::requireId();
        $this->assertManager($actor, $tenant);
        return DB::table('workspace_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.tenant_id', $tenant)->where('m.state', 'active')->whereNull('m.revoked_at')
            ->whereNull('u.privacy_closed_at')->where('u.is_active', true)
            ->orderBy('m.id')->get(['m.id', 'm.user_id', 'u.name', 'm.origin', 'm.joined_at', 'u.tenant_id as primary_tenant_id'])
            ->map(function ($member) use ($tenant, $actor): array {
                $roles = DB::table('workspace_membership_roles as wr')->join('roles as r', 'r.id', '=', 'wr.role_id')
                    ->where('wr.tenant_id', $tenant)->where('r.tenant_id', $tenant)->where('wr.user_id', $member->user_id)->pluck('r.slug')->all();
                if ((int) $member->primary_tenant_id === $tenant) {
                    $roles = DB::table('role_user as ru')->join('roles as r', 'r.id', '=', 'ru.role_id')
                        ->where('r.tenant_id', $tenant)->where('ru.user_id', $member->user_id)->pluck('r.slug')->all();
                }
                return ['id' => (int) $member->id, 'name' => $member->name, 'roles' => $roles,
                    'origin' => $member->origin, 'joined_at' => $member->joined_at,
                    'manageable' => $member->origin === 'pilot_invitation' && (int) $member->user_id !== (int) $actor->id
                        && (int) $member->primary_tenant_id !== $tenant];
            })->all();
    }

    public function revoke(User $actor, int $membershipId): void
    {
        $tenant = TenantContext::requireId();
        $this->assertManager($actor, $tenant);
        DB::transaction(function () use ($actor, $membershipId, $tenant): void {
            $user = $this->lockedIdentity($actor);
            $this->assertManager($user, $tenant);
            $m = DB::table('workspace_memberships')->where('tenant_id', $tenant)->where('id', $membershipId)
                ->lockForUpdate()->firstOrFail();
            abort_unless($m->origin === 'pilot_invitation' && (int) $m->user_id !== (int) $user->id, 403);
            if ($m->state === 'revoked') return;
            // Do not delete economic history or role evidence. Version invalidates every old secondary JWT.
            abort_if(DB::table('users')->where('id', $m->user_id)->where('tenant_id', $tenant)->exists(), 403);
            $roleIds = DB::table('workspace_membership_roles')->where('tenant_id', $tenant)->where('user_id', $m->user_id)->pluck('role_id');
            abort_if(DB::table('permission_role as pr')->join('permissions as p', 'p.id', '=', 'pr.permission_id')
                ->whereIn('pr.role_id', $roleIds)->whereNotIn('p.key', $user->grantedPermissions())->exists(), 403);
            DB::table('workspace_memberships')->where('id', $m->id)->update([
                'state' => 'revoked', 'revoked_at' => now(), 'context_version' => DB::raw('context_version + 1'), 'updated_at' => now(),
            ]);
            $this->audit($tenant, (int) $m->user_id, (int) $user->id, 'workspace_pilot_revoked');
        }, 3);
    }

    private function audit(int $tenant, int $subject, int $actor, string $event): void
    {
        DB::table('auth_security_events')->insert([
            'tenant_id' => $tenant, 'user_id' => $subject, 'actor_user_id' => $actor,
            'event_type' => $event, 'ip_hash' => null, 'created_at' => now(),
        ]);
    }
}
