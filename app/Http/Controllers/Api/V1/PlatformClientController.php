<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\CompanyPlan;
use App\Services\PlatformClientDirectory as Directory;
use App\Services\PlatformMfa;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class PlatformClientController extends Controller
{
    private function reply(mixed $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'no-store, private');
    }

    private function companyRow(int $company): object
    {
        return DB::table('tenants')->where('id', $company)->firstOrFail(['id', 'name', 'slug', 'is_active', 'saas_managed', 'saas_plan_id', 'created_at', 'updated_at']);
    }

    private function filters(Request $request, array $extra = []): array
    {
        return $request->validate(array_merge([
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:10', 'max:100'],
            'direction' => ['sometimes', 'in:asc,desc'],
        ], $extra));
    }

    public function companies(Request $request): JsonResponse
    {
        $v = $this->filters($request, [
            'status' => ['sometimes', 'in:active,inactive'],
            'plan_id' => ['sometimes', 'integer', 'min:1'],
            'kind' => ['sometimes', 'in:company,personal,legacy'],
            'engagement' => ['sometimes', 'in:recent,idle'],
            'sort' => ['sometimes', 'in:name,created_at,last_activity,users_count,vehicles_count'],
        ]);
        $members = DB::table('users as u')->where(function (Builder $q): void {
            $q->whereColumn('u.tenant_id', 't.id')->orWhereExists(fn (Builder $m) => $m->selectRaw('1')->from('workspace_memberships as wm')->whereColumn('wm.user_id', 'u.id')->whereColumn('wm.tenant_id', 't.id')->where('wm.state', 'active')->whereNull('wm.revoked_at'));
        })->whereNull('u.privacy_closed_at');
        // Correlated production subscription, same eligibility/order as CompanyPlan::paid.
        $effective = DB::table('saas_subscriptions as s')->join('saas_plans as sp', 'sp.id', '=', 's.plan_id')
            ->whereColumn('s.tenant_id', 't.id')->where('s.environment', 'production')
            ->where('s.paid_until', '>', now())->whereNotIn('s.status', ['superseded', 'conflict'])
            ->orderByDesc('s.created_at')->orderByDesc('s.id')->limit(1);
        $latest = DB::table('saas_subscriptions as s')->whereColumn('s.tenant_id', 't.id')->where('s.environment', 'production')->orderByDesc('s.created_at')->orderByDesc('s.id')->limit(1);
        $query = DB::table('tenants as t')
            ->leftJoin('saas_plans as plan', 'plan.id', '=', 't.saas_plan_id')
            ->leftJoin('workspace_profiles as p', 'p.tenant_id', '=', 't.id')
            ->leftJoin('users as owner', 'owner.id', '=', 'p.owner_user_id')
            ->select('t.id', 't.name', 't.slug', 't.is_active', 't.saas_managed', 't.saas_plan_id', 't.created_at', 'p.kind', 'owner.name as owner_name', 'plan.name as base_plan_name')
            ->selectSub((clone $effective)->selectRaw('CASE WHEN s.snapshot_at IS NOT NULL THEN COALESCE(s.plan_name_snapshot, sp.name) ELSE sp.name END'), 'paid_plan_name')
            ->selectSub((clone $latest)->select('s.status'), 'subscription_status')
            ->selectSub((clone $latest)->select('s.paid_until'), 'subscription_paid_until')
            ->selectSub((clone $members)->selectRaw('COUNT(*)'), 'users_count')
            ->selectSub((clone $members)->selectRaw('MAX(u.last_activity)'), 'last_activity')
            ->selectSub(DB::table('repasse_cases as v')->whereColumn('v.tenant_id', 't.id')->whereNull('v.admin_deleted_at')->selectRaw('COUNT(*)'), 'vehicles_count');
        Directory::search($query, trim($v['search'] ?? ''), ['t.name', 't.slug', 'owner.name']);
        if (isset($v['status'])) {
            $query->where('t.is_active', $v['status'] === 'active');
        }
        if (isset($v['plan_id'])) {
            $query->where('t.saas_plan_id', $v['plan_id']);
        }
        if (($v['kind'] ?? null) === 'legacy') {
            $query->whereNull('p.kind');
        } elseif (isset($v['kind'])) {
            $query->where('p.kind', $v['kind']);
        }
        if (isset($v['engagement'])) {
            $recent = (clone $members)->where('u.last_activity', '>=', now()->subDays(30))->selectRaw('1');
            $v['engagement'] === 'recent' ? $query->whereExists($recent) : $query->whereNotExists($recent);
        }
        $sort = $v['sort'] ?? 'created_at';
        $sort = in_array($sort, ['name', 'created_at'], true) ? 't.'.$sort : $sort;
        return $this->reply($query->orderBy($sort, $v['direction'] ?? 'desc')->orderBy('t.id')->paginate($v['per_page'] ?? 25));
    }

    public function company(Request $request, int $company): JsonResponse
    {
        $row = $this->companyRow($company);
        $profile = DB::table('workspace_profiles as p')->leftJoin('users as u', 'u.id', '=', 'p.owner_user_id')->where('p.tenant_id', $company)->first(['p.kind', 'p.owner_user_id', 'u.name as owner_name']);
        $users = Directory::members($company);
        $vehicles = DB::table('repasse_cases')->where('tenant_id', $company);
        $plan = CompanyPlan::forTenant($company, true);
        if ($plan && !in_array('commercial.read', \App\Services\PlatformScopes::keys((int) $request->user('api')->id), true)) {
            $plan = ['id' => $plan->id, 'name' => $plan->name];
        }
        return $this->reply(['data' => [
            'company' => $row, 'profile' => $profile,
            'counts' => [
                'identities' => (clone $users)->count(),
                'active_identities' => (clone $users)->where('u.is_active', true)->whereNull('u.privacy_closed_at')->count(),
                'registered_links' => DB::table('workspace_memberships')->where('tenant_id', $company)->where('state', 'active')->whereNull('revoked_at')->count(),
                'vehicles' => (clone $vehicles)->whereNull('admin_deleted_at')->count(),
                'sold' => (clone $vehicles)->whereNull('admin_deleted_at')->whereNotNull('sold_on')->count(),
            ],
            'plan' => $plan,
            'last_activity' => (clone $users)->max('u.last_activity'),
        ]]);
    }

    public function companyUsers(Request $request, int $company): JsonResponse
    {
        $this->companyRow($company);
        return $this->usersList($request, $company);
    }

    public function users(Request $request): JsonResponse
    {
        return $this->usersList($request, null);
    }

    private function usersList(Request $request, ?int $company): JsonResponse
    {
        $v = $this->filters($request, [
            'status' => ['sometimes', 'in:active,blocked,closed'],
            'link' => ['sometimes', 'in:primary,secondary'],
            'sort' => ['sometimes', 'in:name,created_at,last_activity,last_observed_login'],
        ]);
        $q = $company === null ? DB::table('users as u') : Directory::members($company);
        $q->join('tenants as t', 't.id', '=', 'u.tenant_id')->select(Directory::identityColumns())->addSelect('t.name as primary_company');
        if ($company !== null) {
            $q->leftJoin('workspace_memberships as m', fn ($join) => $join->on('m.user_id', '=', 'u.id')->where('m.tenant_id', $company))->addSelect('m.state as membership_state', 'm.revoked_at', 'm.joined_at');
            if (isset($v['link'])) {
                $q->where('u.tenant_id', $v['link'] === 'primary' ? '=' : '!=', $company);
            }
        }
        Directory::search($q, trim($v['search'] ?? ''), ['u.name', 'u.email', 't.name']);
        if (($v['status'] ?? null) === 'closed') {
            $q->whereNotNull('u.privacy_closed_at');
        } elseif (isset($v['status'])) {
            $q->whereNull('u.privacy_closed_at')->where('u.is_active', $v['status'] === 'active');
        }
        $page = $q->orderBy('u.'.($v['sort'] ?? 'created_at'), $v['direction'] ?? 'desc')->orderBy('u.id')->paginate($v['per_page'] ?? 25);
        if ($company !== null) {
            $page->setCollection(Directory::attachRoles($page->getCollection(), $company));
        } else {
            $page->through(function ($u) {
                $u->status = Directory::status($u);
                return $u;
            });
        }
        return $this->reply($page);
    }

    public function user(int $user): JsonResponse
    {
        $u = DB::table('users as u')->join('tenants as t', 't.id', '=', 'u.tenant_id')->where('u.id', $user)->firstOrFail([...Directory::identityColumns(), 't.name as primary_company']);
        $u->status = Directory::status($u);
        $links = DB::table('workspace_memberships as m')->join('tenants as t', 't.id', '=', 'm.tenant_id')->leftJoin('workspace_profiles as p', 'p.tenant_id', '=', 'm.tenant_id')->where('m.user_id', $user)
            ->orderBy('t.name')->get(['m.tenant_id', 't.name', 'm.state', 'm.origin', 'm.joined_at', 'm.revoked_at', 't.is_active', 'p.owner_user_id']);
        $primaryRoles = DB::table('role_user as p')->join('roles as r', 'r.id', '=', 'p.role_id')->where('p.user_id', $user)->where('r.tenant_id', $u->tenant_id)->get(['r.tenant_id', 'r.slug', 'r.name'])->groupBy('tenant_id');
        $otherRoles = DB::table('workspace_membership_roles as p')->join('roles as r', 'r.id', '=', 'p.role_id')->where('p.user_id', $user)->whereColumn('r.tenant_id', 'p.tenant_id')->get(['p.tenant_id', 'r.slug', 'r.name'])->groupBy('tenant_id');
        if (! $links->contains(fn ($m) => (int) $m->tenant_id === (int) $u->tenant_id)) {
            $links->prepend((object) ['tenant_id' => $u->tenant_id, 'name' => $u->primary_company, 'state' => 'unregistered', 'joined_at' => null, 'revoked_at' => null, 'is_active' => null]);
        }
        $links->transform(function ($m) use ($u, $primaryRoles, $otherRoles) {
            $m->type = (int) $m->tenant_id === (int) $u->tenant_id ? 'primary' : 'secondary';
            $protected = (int) ($m->owner_user_id ?? 0) === (int) $u->id;
            $m->revocable = ! $protected && $m->type === 'secondary' && ($m->origin ?? null) === 'pilot_invitation' && $m->state === 'active' && $m->revoked_at === null;
            $m->roles = ($m->type === 'primary' ? $primaryRoles : $otherRoles)->get($m->tenant_id, collect())->values();
            $m->role_changeable = ! $protected && $m->state === 'active' && $m->revoked_at === null
                && (bool) $m->is_active && ($m->type === 'primary' || ($m->origin ?? null) === 'pilot_invitation')
                && $m->roles->every(fn ($role) => in_array($role->slug, ['tenant_admin', 'tenant_user'], true));
            unset($m->owner_user_id);
            return $m;
        });
        return $this->reply(['data' => ['user' => $u, 'links' => $links, 'platform_operator' => Directory::isOperator($user), 'vehicle_count' => DB::table('repasse_cases')->where('created_by', $user)->whereNull('admin_deleted_at')->count()]]);
    }

    public function companyVehicles(Request $request, int $company): JsonResponse
    {
        $this->companyRow($company);
        return $this->vehiclesList($request, 'v.tenant_id', $company);
    }

    public function userVehicles(Request $request, int $user): JsonResponse
    {
        DB::table('users')->where('id', $user)->firstOrFail(['id']);
        return $this->vehiclesList($request, 'v.created_by', $user);
    }

    public function vehicles(Request $request): JsonResponse
    {
        return $this->vehiclesList($request, null, null);
    }

    private function vehiclesList(Request $request, ?string $column, ?int $id): JsonResponse
    {
        $v = $this->filters($request, ['status' => ['sometimes', 'in:active,sold,removed,all']]);
        $q = DB::table('repasse_cases as v')->join('tenants as t', 't.id', '=', 'v.tenant_id')->leftJoin('users as owner', 'owner.id', '=', 'v.created_by')->when($column !== null, fn (Builder $query) => $query->where($column, $id))
            ->select('v.id', 'v.tenant_id', 't.name as company_name', 'v.title', 'v.plate', 'v.brand', 'v.model', 'v.model_year', 'v.status', 'v.sold_on', 'v.admin_deleted_at', 'v.created_at', 'owner.name as owner_name')
            ->selectSub(DB::table('repasse_case_evidence as e')->whereColumn('e.repasse_case_id', 'v.id')->whereColumn('e.tenant_id', 'v.tenant_id')->whereNull('e.archived_at')->where('e.mime', 'like', 'image/%')->where(fn ($f) => $f->where('e.document_type', 'foto_veiculo')->orWhereNull('e.document_type'))->orderByDesc('e.is_cover')->orderByDesc('e.id')->limit(1)->select('e.id'), 'image_document_id');
        $status = $v['status'] ?? 'all';
        if ($status === 'removed') {
            $q->whereNotNull('v.admin_deleted_at');
        } elseif ($status !== 'all') {
            $q->whereNull('v.admin_deleted_at');
            $status === 'sold' ? $q->whereNotNull('v.sold_on') : $q->whereNull('v.sold_on')->where('v.status', 'draft');
        }
        Directory::search($q, trim($v['search'] ?? ''), ['v.title', 'v.plate', 'v.brand', 'v.model', 't.name', 'owner.name']);
        return $this->reply($q->orderBy('v.id', $v['direction'] ?? 'desc')->paginate($v['per_page'] ?? 25));
    }

    public function activity(Request $request, int $user): JsonResponse
    {
        DB::table('users')->where('id', $user)->firstOrFail(['id']);
        $v = $this->filters($request, ['source' => ['sometimes', 'in:security,operation'], 'from' => ['sometimes', 'date_format:Y-m-d'], 'to' => ['sometimes', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])]]);
        $security = DB::table('auth_security_events as e')->leftJoin('users as a', 'a.id', '=', 'e.actor_user_id')->where('e.user_id', $user)
            ->selectRaw("e.id as event_id, 'security' as source, e.event_type, a.name as actor_name, e.tenant_id, NULL as vehicle_id, e.created_at");
        $operation = DB::table('repasse_case_events as e')->join('repasse_cases as v', function ($join): void {
            $join->on('v.id', '=', 'e.repasse_case_id')->on('v.tenant_id', '=', 'e.tenant_id');
        })->where('e.actor_user_id', $user)->selectRaw("e.id as event_id, 'operation' as source, e.event_type, NULL as actor_name, e.tenant_id, v.id as vehicle_id, e.created_at");
        // Do not return arbitrary event details or sensitive payloads.
        $q = DB::query()->fromSub($security->unionAll($operation), 'events');
        if (isset($v['source'])) {
            $q->where('source', $v['source']);
        }
        if (isset($v['from'])) {
            $q->whereDate('created_at', '>=', $v['from']);
        }
        if (isset($v['to'])) {
            $q->whereDate('created_at', '<=', $v['to']);
        }
        Directory::search($q, trim($v['search'] ?? ''), ['event_type', 'actor_name']);
        return $this->reply($q->orderByDesc('created_at')->orderBy('source')->orderByDesc('event_id')->paginate($v['per_page'] ?? 25));
    }

    public function companyAudit(Request $request, int $company): JsonResponse
    {
        $this->companyRow($company);
        return $this->audit($request, 'company', $company);
    }

    public function userAudit(Request $request, int $user): JsonResponse
    {
        DB::table('users')->where('id', $user)->firstOrFail(['id']);
        return $this->audit($request, 'user', $user);
    }

    private function audit(Request $request, string $resource, int $id): JsonResponse
    {
        $v = $this->filters($request);
        $page = DB::table('platform_client_audits as e')->leftJoin('users as a', 'a.id', '=', 'e.actor_id')->where('e.resource', $resource)->where('e.resource_id', $id)->orderByDesc('e.id')
            ->paginate($v['per_page'] ?? 25, ['e.id', 'e.action', 'e.reason', 'e.before_json', 'e.after_json', 'e.created_at', 'a.name as actor_name']);
        $page->through(function ($row) {
            $row->before = json_decode($row->before_json, true);
            $row->after = json_decode($row->after_json, true);
            unset($row->before_json, $row->after_json);
            return $row;
        });
        return $this->reply($page);
    }

    private function confirm(Request $request, array $rules): array
    {
        if (! PlatformMfa::authorized($request)) {
            abort(response()->json(['message' => 'Ative e confirme o segundo fator antes de editar clientes.', 'code' => 'platform_mfa_required'], 403)->header('Cache-Control', 'no-store, private'));
        }
        $v = $request->validate([
            ...$rules,
            // Optional compatibility fields. MFA, role and scope checks remain
            // mandatory for this administrative surface.
            'password' => ['sometimes', 'nullable', 'string', 'max:1024'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        if (filled($v['password'] ?? null)) {
            abort_unless(Hash::check($v['password'], $request->user('api')->password), 403, 'Senha de confirmação inválida.');
        }
        $reason = trim((string) ($v['reason'] ?? ''));
        $v['reason'] = $reason !== '' ? $reason : 'Intervenção administrativa pelo operador autenticado.';
        return $v;
    }

    private function record(Request $request, string $resource, int $id, string $action, array $before, array $after, string $reason): void
    {
        DB::table('platform_client_audits')->insert([
            'actor_id' => $request->user('api')->id, 'resource' => $resource, 'resource_id' => $id,
            'action' => $action, 'reason' => trim($reason), 'before_json' => json_encode($before, JSON_THROW_ON_ERROR),
            'after_json' => json_encode($after, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }

    public function updateCompany(Request $request, int $company): JsonResponse
    {
        $v = $this->confirm($request, ['name' => ['required', 'string', 'max:180'], 'is_active' => ['required', 'boolean']]);
        $name = trim($v['name']);
        abort_if($name === '', 422, 'Nome obrigatório.');
        DB::transaction(function () use ($request, $company, $v, $name): void {
            $row = DB::table('tenants')->where('id', $company)->lockForUpdate()->firstOrFail(['id', 'name', 'is_active']);
            if (! $v['is_active']) {
                abort_if(DB::table('users as u')->join('role_user as p', 'p.user_id', '=', 'u.id')->join('roles as r', 'r.id', '=', 'p.role_id')->where('u.tenant_id', $company)->whereNull('r.tenant_id')->where('r.slug', 'platform_admin')->exists(), 409, 'Empresa de operador global não pode ser suspensa.');
            }
            $before = ['name' => $row->name, 'is_active' => (bool) $row->is_active];
            $after = ['name' => $name, 'is_active' => (bool) $v['is_active']];
            if ($before !== $after) {
                DB::table('tenants')->where('id', $company)->update([...$after, 'updated_at' => now()]);
                if ($before['is_active'] !== $after['is_active']) {
                    // Invalidate secondary context versions without revoking unrelated memberships.
                    DB::table('workspace_memberships')->where('tenant_id', $company)->increment('context_version');
                    DB::table('users')->where('tenant_id', $company)->increment('auth_version');
                }
                $this->record($request, 'company', $company, 'company_updated', $before, $after, $v['reason']);
            }
        }, 3);
        return $this->reply(['data' => $this->companyRow($company)]);
    }

    public function updateUser(Request $request, int $user): JsonResponse
    {
        $v = $this->confirm($request, ['name' => ['required', 'string', 'max:255'], 'phone' => ['present', 'nullable', 'string', 'max:40'], 'is_active' => ['required', 'boolean']]);
        $name = trim($v['name']);
        abort_if($name === '', 422, 'Nome obrigatório.');
        DB::transaction(function () use ($request, $user, $v, $name): void {
            $row = DB::table('users')->where('id', $user)->lockForUpdate()->firstOrFail(['id', 'name', 'phone', 'is_active', 'privacy_closed_at', 'auth_version']);
            abort_if($row->privacy_closed_at !== null || Directory::isOperator($user), 409, 'Identidade encerrada ou operador global protegido.');
            $before = ['name' => $row->name, 'phone' => $row->phone, 'is_active' => (bool) $row->is_active];
            $after = ['name' => $name, 'phone' => $v['phone'] === null ? null : trim($v['phone']), 'is_active' => (bool) $v['is_active']];
            if ($before !== $after) {
                DB::table('users')->where('id', $user)->update([...$after, 'auth_version' => (int) $row->auth_version + 1, 'updated_at' => now()]);
                // Audit changes without duplicating phone numbers.
                $before['phone'] = $before['phone'] !== null ? 'informado' : null;
                $after['phone'] = $after['phone'] !== null ? 'informado' : null;
                $this->record($request, 'user', $user, 'user_updated', $before, $after, $v['reason']);
            }
        }, 3);
        return $this->reply(['data' => ['id' => $user]]);
    }

    public function revokeSessions(Request $request, int $user): JsonResponse
    {
        $v = $this->confirm($request, []);
        DB::transaction(function () use ($request, $user, $v): void {
            $row = DB::table('users')->where('id', $user)->lockForUpdate()->firstOrFail(['id', 'auth_version', 'privacy_closed_at']);
            abort_if($row->privacy_closed_at !== null || Directory::isOperator($user), 409, 'Identidade encerrada ou operador global protegido.');
            DB::table('users')->where('id', $user)->increment('auth_version');
            $this->record($request, 'user', $user, 'sessions_revoked', ['version' => (int) $row->auth_version], ['version' => (int) $row->auth_version + 1], $v['reason']);
        }, 3);
        return $this->reply(['data' => ['id' => $user]]);
    }

    public function revokeMembership(Request $request, int $user, int $company): JsonResponse
    {
        $v = $this->confirm($request, []);
        DB::transaction(function () use ($request, $user, $company, $v): void {
            $identity = DB::table('users')->where('id', $user)->lockForUpdate()->firstOrFail(['id', 'tenant_id', 'privacy_closed_at']);
            abort_if((int) $identity->tenant_id === $company || $identity->privacy_closed_at !== null || Directory::isOperator($user), 409, 'Vínculo principal ou identidade protegida.');
            abort_if(DB::table('workspace_profiles')->where('tenant_id', $company)->where('owner_user_id', $user)->exists(), 409, 'O proprietário do espaço não pode ser removido.');
            $m = DB::table('workspace_memberships')->where('user_id', $user)->where('tenant_id', $company)->lockForUpdate()->firstOrFail();
            abort_unless($m->origin === 'pilot_invitation' && $m->state === 'active' && $m->revoked_at === null, 409, 'Vínculo não elegível para revogação.');
            DB::table('workspace_memberships')->where('id', $m->id)->update([
                'state' => 'revoked', 'revoked_at' => now(), 'context_version' => DB::raw('context_version + 1'), 'updated_at' => now(),
            ]);
            $this->record($request, 'user', $user, 'membership_revoked', ['company_id' => $company, 'state' => 'active'], ['company_id' => $company, 'state' => 'revoked'], $v['reason']);
            $this->record($request, 'company', $company, 'membership_revoked', ['user_id' => $user, 'state' => 'active'], ['user_id' => $user, 'state' => 'revoked'], $v['reason']);
        }, 3);
        return $this->reply(['data' => ['id' => $user]]);
    }

    public function roles(int $company): JsonResponse
    {
        $this->companyRow($company);
        return $this->reply(['data' => DB::table('roles')->where('tenant_id', $company)->whereIn('slug', ['tenant_admin', 'tenant_user'])->orderBy('name')->get(['id', 'slug', 'name'])]);
    }

    public function changeRole(Request $request, int $user, int $company): JsonResponse
    {
        $v = $this->confirm($request, ['role_id' => ['required', 'integer', 'min:1']]);
        DB::transaction(function () use ($request, $user, $company, $v): void {
            $tenant = DB::table('tenants')->where('id', $company)->lockForUpdate()->firstOrFail(['id', 'is_active']);
            abort_unless($tenant->is_active, 409, 'Empresa suspensa.');
            $identity = DB::table('users')->where('id', $user)->lockForUpdate()->firstOrFail(['id', 'tenant_id', 'is_active', 'privacy_closed_at', 'auth_version']);
            abort_if(! $identity->is_active || $identity->privacy_closed_at !== null || Directory::isOperator($user), 409, 'Identidade protegida ou inativa.');
            abort_if(DB::table('workspace_profiles')->where('tenant_id', $company)->where('owner_user_id', $user)->exists(), 409, 'Papel do proprietário protegido.');
            $m = DB::table('workspace_memberships')->where('user_id', $user)->where('tenant_id', $company)->lockForUpdate()->firstOrFail();
            $primary = (int) $identity->tenant_id === $company;
            abort_unless($m->state === 'active' && $m->revoked_at === null && ($primary || $m->origin === 'pilot_invitation'), 409, 'Vínculo não elegível.');
            $role = DB::table('roles')->where('tenant_id', $company)->where('id', $v['role_id'])->whereIn('slug', ['tenant_admin', 'tenant_user'])->lockForUpdate()->firstOrFail(['id', 'slug']);
            $pivot = $primary ? 'role_user' : 'workspace_membership_roles';
            $links = DB::table($pivot)->where('user_id', $user);
            if (! $primary) {
                $links->where('tenant_id', $company);
            }
            $old = (clone $links)->pluck('role_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $eligible = DB::table('roles')->whereIn('id', $old)->where('tenant_id', $company)->whereIn('slug', ['tenant_admin', 'tenant_user'])->count();
            abort_unless($eligible === count($old), 409, 'Papéis personalizados ou inconsistentes exigem análise específica.');
            if ($old === [(int) $role->id]) {
                return;
            }
            if ($primary && $role->slug !== 'tenant_admin') {
                $wasAdmin = DB::table('roles')->whereIn('id', $old)->where('slug', 'tenant_admin')->exists();
                if ($wasAdmin) {
                    $otherAdmin = DB::table('role_user as p')->join('roles as r', 'r.id', '=', 'p.role_id')->join('users as u', 'u.id', '=', 'p.user_id')
                        ->where('r.tenant_id', $company)->where('r.slug', 'tenant_admin')->where('u.tenant_id', $company)
                        ->where('u.id', '!=', $user)->where('u.is_active', true)->whereNull('u.privacy_closed_at')
                        ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('workspace_memberships as wm')->whereColumn('wm.user_id', 'u.id')->where('wm.tenant_id', $company)->where('wm.state', 'active')->whereNull('wm.revoked_at'))->exists();
                    abort_unless($otherAdmin, 409, 'Não é possível remover o último administrador principal ativo.');
                }
            }
            $links->delete();
            $record = ['user_id' => $user, 'role_id' => (int) $role->id];
            if (! $primary) {
                $record['tenant_id'] = $company;
            }
            DB::table($pivot)->insert($record);
            if ($primary) {
                DB::table('users')->where('id', $user)->increment('auth_version');
            } else {
                DB::table('workspace_memberships')->where('id', $m->id)->increment('context_version');
            }
            $before = ['company_id' => $company, 'role_ids' => implode(', ', $old)];
            $after = ['company_id' => $company, 'role_ids' => (string) $role->id];
            $this->record($request, 'user', $user, 'membership_role_changed', $before, $after, $v['reason']);
            $this->record($request, 'company', $company, 'membership_role_changed', ['user_id' => $user, ...$before], ['user_id' => $user, ...$after], $v['reason']);
        }, 3);
        return $this->reply(['data' => ['id' => $user]]);
    }

    public function removeVehicle(Request $request, int $vehicle): JsonResponse
    {
        return app(PlatformVehicleController::class)->destroy($request, $vehicle);
    }
}

