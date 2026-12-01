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
    public static function enabled(): bool
    {
        return app()->environment(['local', 'testing']) && (bool) config('auth.workspace_pilot_enabled')
            && (bool) config('jwt.blacklist_enabled') && (bool) config('auth.require_workspace_membership');
    }

    public static function allowsRoute(Request $request): bool
    {
        return $request->routeIs(
            'api.v1.auth.me', 'api.v1.auth.access', 'api.v1.auth.logout',
            'api.v1.auth.workspaces.index', 'api.v1.auth.workspaces.store', 'api.v1.auth.workspaces.switch',
            'api.v1.auth.workspaces.invitations', 'api.v1.auth.workspaces.invite', 'api.v1.auth.workspaces.accept',
            'api.v1.auth.workspaces.members', 'api.v1.auth.workspaces.revoke',
            'api.v1.auth.workspaces.roles', 'api.v1.auth.workspaces.assign', 'api.v1.auth.workspaces.decline',
            'api.v1.auth.usage-profile.update', 'api.v1.auth.preferences.update', 'api.v1.auth.password',
            'api.v1.billing.checkout', 'api.v1.billing.cancel',
            'api.v1.cases.index', 'api.v1.cases.store', 'api.v1.cases.show', 'api.v1.cases.update',
            'api.v1.vehicle.lookup.catalog', 'api.v1.vehicle.lookup.quote', 'api.v1.vehicle.lookup.plate',
            'api.v1.billing.overview',
            'api.v1.cases.checklist',
            'api.v1.cases.checklist.store',
            'api.v1.cases.checklist.update',
            'api.v1.cases.closeout.review',
            'api.v1.cases.complete',
            'api.v1.cases.events',
            'api.v1.cases.evidence',
            'api.v1.cases.evidence.archive',
            'api.v1.cases.evidence.download',
            'api.v1.cases.evidence.replace',
            'api.v1.cases.evidence.store',
            'api.v1.cases.evidence.update',
            'api.v1.cases.finance.categories',
            'api.v1.cases.finance.categories.store',
            'api.v1.cases.finance.categories.update',
            'api.v1.cases.finance.entries',
            'api.v1.cases.finance.entries.documents.attach',
            'api.v1.cases.finance.entries.documents.detach',
            'api.v1.cases.finance.entries.documents.download',
            'api.v1.cases.finance.entries.events',
            'api.v1.cases.finance.entries.realize',
            'api.v1.cases.finance.entries.replace',
            'api.v1.cases.finance.entries.show',
            'api.v1.cases.finance.entries.store',
            'api.v1.cases.finance.entries.void',
            'api.v1.cases.finance.export',
            'api.v1.cases.finance.report',
            'api.v1.cases.finance.summary',
            'api.v1.cases.fuel.index',
            'api.v1.cases.fuel.update',
            'api.v1.cases.notes',
            'api.v1.cases.notes.store',
            'api.v1.cases.parties.attach',
            'api.v1.cases.parties.detach',
            'api.v1.cases.partnerships.destroy',
            'api.v1.cases.partnerships.index',
            'api.v1.cases.partnerships.store',
            'api.v1.cases.sale.complete',
            'api.v1.cases.tasks',
            'api.v1.cases.tasks.store',
            'api.v1.cases.tasks.update',
            'api.v1.operations.agenda.attach',
            'api.v1.operations.agenda.attachments',
            'api.v1.operations.agenda.index',
            'api.v1.operations.agenda.show',
            'api.v1.operations.agenda.store',
            'api.v1.operations.agenda.update',
            'api.v1.operations.assignees',
            'api.v1.operations.dashboard',
            'api.v1.operations.expense_categories',
            'api.v1.operations.export',
            'api.v1.operations.native_bi',
            'api.v1.operations.task',
            'api.v1.operations.tasks',
            'api.v1.operations.vehicles',
            'api.v1.parties.events',
            'api.v1.parties.index',
            'api.v1.parties.links.index',
            'api.v1.parties.links.store',
            'api.v1.parties.links.update',
            'api.v1.parties.show',
            'api.v1.parties.status',
            'api.v1.parties.store',
            'api.v1.parties.update',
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
        if (! WorkspaceMembershipRegistry::allowsPrimary($user, $primary) ||
            ! Tenant::query()->whereKey($primary)->where('is_active', true)->exists()) {
            return false;
        }
        if ($primary === $tenantId) {
            return true;
        }
        if (! self::enabled() || self::isOperator($user) || $user->email_verified_at === null || ! is_int($version)) {
            return false;
        }

        return DB::table('workspace_memberships as m')->join('tenants as t', 't.id', '=', 'm.tenant_id')
            ->where('m.user_id', $user->id)->where('m.tenant_id', $tenantId)
            ->where('m.state', 'active')->whereNull('m.revoked_at')->where('m.context_version', $version)
            ->where('t.is_active', true)->whereExists(function ($q): void {
                $q->selectRaw('1')->from('workspace_membership_roles as wr')
                    ->join('roles as r', 'r.id', '=', 'wr.role_id')
                    ->whereColumn('wr.user_id', 'm.user_id')->whereColumn('wr.tenant_id', 'm.tenant_id')
                    ->whereColumn('r.tenant_id', 'm.tenant_id')->where('r.slug', '!=', 'platform_admin');
            })->exists();
    }

    public function assertEnabled(User $user): void
    {
        abort_unless(self::enabled() && ! self::isOperator($user), 404);
        abort_unless($user->email_verified_at !== null, 403, 'Confirme seu e-mail.');
    }

    private function lockedIdentity(User $actor): User
    {
        $user = User::withoutGlobalScope('tenant')->whereKey($actor->id)->lockForUpdate()->firstOrFail();
        abort_unless($user->is_active && $user->privacy_closed_at === null
            && (int) $user->auth_version === (int) $actor->auth_version
            && WorkspaceMembershipRegistry::allowsPrimary($user, (int) $user->tenant_id)
            && Tenant::query()->whereKey($user->tenant_id)->where('is_active', true)->exists(), 401);
        $this->assertEnabled($user);
        if (($context = TenantContext::current()) !== null) {
            $payload = \PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth::parseToken()->getPayload();
            abort_unless(self::allowsSession($user, $context, $payload->get('wsv')), 401);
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

    private function grant(User $user, int $tenantId, int $roleId, string $origin): void
    {
        abort_if((int) $user->tenant_id === $tenantId, 409, 'Vínculo primário existente.');
        abort_unless(DB::table('roles')->where('id', $roleId)->where('tenant_id', $tenantId)
            ->whereIn('slug', ['tenant_admin', 'tenant_user'])->exists(), 403);
        abort_if(DB::table('workspace_memberships')->where('user_id', $user->id)->where('tenant_id', $tenantId)->exists(),
            409, 'Já existe vínculo. A reativação não faz parte do piloto.');
        $now = now();
        DB::table('workspace_memberships')->insert([
            'user_id' => $user->id, 'tenant_id' => $tenantId, 'state' => 'active',
            'origin' => $origin, 'context_version' => 1, 'joined_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('workspace_membership_roles')->insert([
            'user_id' => $user->id, 'tenant_id' => $tenantId, 'role_id' => $roleId,
        ]);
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
                    'can_manage_members' => $this->canManage($user, $id),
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

    private function canManage(User $user, int $tenant): bool
    {
        $profile = DB::table('workspace_profiles')->where('tenant_id', $tenant)->first();
        if ($profile?->kind === 'personal') return false;
        if ($profile && (int) $profile->owner_user_id !== (int) $user->id) return false;
        if (! $profile && (int) $user->tenant_id !== $tenant) return false;
        $pivot = (int) $user->tenant_id === $tenant ? 'role_user' : 'workspace_membership_roles';
        $roles = DB::table($pivot.' as ru')->join('roles as r', 'r.id', '=', 'ru.role_id')
            ->where('ru.user_id', $user->id)->where('r.tenant_id', $tenant)->where('r.slug', 'tenant_admin');
        if ($pivot === 'workspace_membership_roles') $roles->where('ru.tenant_id', $tenant);
        return $roles->exists() && WorkspaceDirectory::can((int) $user->id, 'users.manage', $tenant);
    }

    private function assertManager(User $user, int $tenant): void
    {
        $this->assertEnabled($user);
        abort_unless($this->canManage($user, $tenant), 403);
    }

    public function invite(User $actor, string $email): void
    {
        $tenant = TenantContext::requireId();
        $this->assertManager($actor, $tenant);
        DB::transaction(function () use ($actor, $email, $tenant): void {
            $user = $this->lockedIdentity($actor);
            $this->assertManager($user, $tenant);
            $recipient = User::withoutGlobalScope('tenant')->where('email', Str::lower(trim($email)))
                ->where('is_active', true)->whereNull('privacy_closed_at')->whereNotNull('email_verified_at')->first();
            // Deliberately identical success response for unknown / already enrolled identities.
            if (! $recipient || $recipient->id === $user->id || self::isOperator($recipient)
                || DB::table('workspace_memberships')->where('user_id', $recipient->id)->where('tenant_id', $tenant)->exists()) return;
            $now = now();
            DB::table('workspace_member_invitations')->updateOrInsert([
                'tenant_id' => $tenant, 'recipient_id' => $recipient->id,
            ], [
                'issuer_id' => $user->id, 'email_hash' => hash('sha256', Str::lower(trim($recipient->email))),
                'state' => 'pending', 'expires_at' => $now->copy()->addDays(7), 'resolved_at' => null,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit($tenant, (int) $recipient->id, (int) $user->id, 'workspace_pilot_invited');
        }, 3);
    }

    public function invitations(User $actor): array
    {
        $this->assertEnabled($actor);
        return DB::table('workspace_member_invitations as i')->join('tenants as t', 't.id', '=', 'i.tenant_id')
            ->where('i.recipient_id', $actor->id)->where('i.state', 'pending')->where('i.expires_at', '>', now())
            ->where('i.email_hash', hash('sha256', Str::lower(trim($actor->email))))->where('t.is_active', true)
            ->orderByDesc('i.id')->get(['i.id', 'i.tenant_id', 't.name as workspace_name', 'i.expires_at'])->all();
    }

    public function accept(User $actor, int $invitationId): void
    {
        $this->assertEnabled($actor);
        DB::transaction(function () use ($actor, $invitationId): void {
            $user = $this->lockedIdentity($actor);
            $invite = DB::table('workspace_member_invitations')->where('id', $invitationId)
                ->where('recipient_id', $user->id)->lockForUpdate()->firstOrFail();
            $tenant = (int) $invite->tenant_id;
            abort_unless($invite->state === 'pending' && now()->lt(\Illuminate\Support\Carbon::parse($invite->expires_at))
                && hash_equals($invite->email_hash, hash('sha256', Str::lower(trim($user->email))))
                && Tenant::query()->whereKey($tenant)->where('is_active', true)->exists(), 404);
            $issuer = User::withoutGlobalScope('tenant')->whereKey($invite->issuer_id)->lockForUpdate()->firstOrFail();
            $profile = DB::table('workspace_profiles')->where('tenant_id', $tenant)->first();
            $issuerMembership = DB::table('workspace_memberships')->where('user_id', $issuer->id)
                ->where('tenant_id', $tenant)->first();
            $issuerRole = (int) $issuer->tenant_id === $tenant
                ? DB::table('role_user as ru')->join('roles as r', 'r.id', '=', 'ru.role_id')->where('ru.user_id', $issuer->id)
                : DB::table('workspace_membership_roles as ru')->join('roles as r', 'r.id', '=', 'ru.role_id')
                    ->where('ru.user_id', $issuer->id)->where('ru.tenant_id', $tenant);
            abort_unless($issuerMembership && self::allowsSession($issuer, $tenant, (int) $issuerMembership->context_version)
                && $issuerRole->where('r.tenant_id', $tenant)->where('r.slug', 'tenant_admin')->exists()
                && (! $profile || ($profile->kind === 'company' && (int) $profile->owner_user_id === (int) $issuer->id)), 404);
            $role = DB::table('roles')->where('tenant_id', $tenant)->where('slug', 'tenant_user')->firstOrFail();
            abort_unless($this->canManage($issuer, $tenant), 404);
            foreach (DB::table('permission_role as pr')->join('permissions as p', 'p.id', '=', 'pr.permission_id')->where('pr.role_id', $role->id)->pluck('p.key') as $permission) {
                abort_unless(WorkspaceDirectory::can((int) $issuer->id, $permission, $tenant), 404);
            }
            $this->grant($user, $tenant, (int) $role->id, 'pilot_invitation');
            DB::table('workspace_member_invitations')->where('id', $invite->id)->update([
                'state' => 'accepted', 'resolved_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit($tenant, (int) $user->id, (int) $issuer->id, 'workspace_pilot_accepted');
        }, 3);
    }

    public function members(User $actor): array
    {
        $tenant = TenantContext::requireId();
        $this->assertManager($actor, $tenant);
        return DB::table('workspace_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.tenant_id', $tenant)->where('m.state', 'active')->whereNull('m.revoked_at')
            ->whereNull('u.privacy_closed_at')->where('u.is_active', true)
            ->orderBy('m.id')->get(['m.id', 'u.name', 'm.origin', 'm.joined_at'])
            ->map(function ($member) use ($tenant): array {
                $identity = DB::table('workspace_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
                    ->where('m.id', $member->id)->first(['m.user_id', 'u.tenant_id']);
                $pivot = (int) $identity->tenant_id === $tenant ? 'role_user' : 'workspace_membership_roles';
                $roles = DB::table($pivot.' as ru')->join('roles as r', 'r.id', '=', 'ru.role_id')
                    ->where('ru.user_id', $identity->user_id)->where('r.tenant_id', $tenant);
                if ($pivot === 'workspace_membership_roles') $roles->where('ru.tenant_id', $tenant);
                return [...(array) $member, 'can_revoke' => $member->origin === 'pilot_invitation',
                    'can_assign' => $member->origin === 'pilot_invitation', 'roles' => $roles->get(['r.id', 'r.name', 'r.slug'])->all()];
            })->all();
    }

    public function roleOptions(User $actor): array
    {
        $tenant = TenantContext::requireId();
        $this->assertManager($actor, $tenant);
        return \App\Models\Role::query()->where('tenant_id', $tenant)->where('slug', '!=', 'platform_admin')
            ->with('permissions:id,key')->orderBy('name')->get()
            ->filter(fn ($role) => $role->permissions->every(fn ($p) => WorkspaceDirectory::can((int) $actor->id, $p->key, $tenant)))
            ->map(fn ($role) => ['id' => $role->id, 'name' => $role->name, 'slug' => $role->slug,
                'permissions' => $role->permissions->pluck('key')->all()])->values()->all();
    }

    public function assign(User $actor, int $membershipId, array $roleIds): void
    {
        $tenant = TenantContext::requireId();
        $this->assertManager($actor, $tenant);
        DB::transaction(function () use ($actor, $membershipId, $roleIds, $tenant): void {
            $user = $this->lockedIdentity($actor);
            $this->assertManager($user, $tenant);
            $m = DB::table('workspace_memberships')->where('tenant_id', $tenant)->where('id', $membershipId)
                ->where('state', 'active')->whereNull('revoked_at')->lockForUpdate()->firstOrFail();
            abort_unless($m->origin === 'pilot_invitation' && (int) $m->user_id !== (int) $user->id, 403);
            $allowed = array_column($this->roleOptions($user), 'id');
            $previous = DB::table('workspace_membership_roles')->where('user_id', $m->user_id)
                ->where('tenant_id', $tenant)->pluck('role_id')->map(fn ($id) => (int) $id)->all();
            $roleIds = array_values(array_unique(array_map('intval', $roleIds)));
            abort_if($roleIds === [] || array_diff($roleIds, $allowed) || array_diff($previous, $allowed), 403);
            sort($roleIds); sort($previous);
            if ($roleIds === $previous) return;
            DB::table('workspace_membership_roles')->where('user_id', $m->user_id)->where('tenant_id', $tenant)->delete();
            DB::table('workspace_membership_roles')->insert(array_map(fn ($id) => [
                'user_id' => $m->user_id, 'tenant_id' => $tenant, 'role_id' => $id,
            ], $roleIds));
            DB::table('workspace_memberships')->where('id', $m->id)->update([
                'context_version' => DB::raw('context_version + 1'), 'updated_at' => now(),
            ]);
            $this->audit($tenant, (int) $m->user_id, (int) $user->id, 'workspace_roles_changed');
        }, 3);
    }

    public function decline(User $actor, int $invitationId): void
    {
        $this->assertEnabled($actor);
        DB::transaction(function () use ($actor, $invitationId): void {
            $user = $this->lockedIdentity($actor);
            $invite = DB::table('workspace_member_invitations')->where('id', $invitationId)
                ->where('recipient_id', $user->id)->where('state', 'pending')
                ->where('expires_at', '>', now())->lockForUpdate()->firstOrFail();
            abort_unless(hash_equals($invite->email_hash, hash('sha256', Str::lower(trim($user->email)))), 404);
            DB::table('workspace_member_invitations')->where('id', $invite->id)->update([
                'state' => 'declined', 'resolved_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit((int) $invite->tenant_id, (int) $user->id, (int) $user->id, 'workspace_invitation_declined');
        }, 3);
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
