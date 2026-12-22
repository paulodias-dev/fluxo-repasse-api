<?php

namespace App\Http\Controllers\Api\V1;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Read-only, platform-wide aggregates. Never returns operational records,
 * chat messages, personal finance, attachments or other tenants' private data.
 * Access is guarded by PlatformOperator + JWT/session middleware in routes/billing.php.
 */
final class PlatformAnalyticsController
{
    private function filters(Request $request): array
    {
        $input = $request->validate([
            'days' => ['sometimes', 'integer', 'in:7,30,90,365'],
            'from' => ['required_with:to', 'date_format:Y-m-d'],
            'to' => ['required_with:from', 'date_format:Y-m-d'],
            'environment' => ['sometimes', 'in:production,test,native_test'],
        ]);
        if (isset($input['days']) && isset($input['from'])) {
            throw ValidationException::withMessages(['days' => 'Use período fixo ou datas personalizadas, não ambos.']);
        }
        $today = CarbonImmutable::today();
        $start = isset($input['from'])
            ? CarbonImmutable::createFromFormat('!Y-m-d', $input['from'])->startOfDay()
            : $today->subDays(((int) ($input['days'] ?? 30)) - 1);
        $end = isset($input['to'])
            ? CarbonImmutable::createFromFormat('!Y-m-d', $input['to'])->endOfDay()
            : $today->endOfDay();
        $days = $start->diffInDays($end->startOfDay()) + 1;
        if ($start->gt($end) || $days < 1 || $days > 366 ||
            $start->gt($today) || $end->startOfDay()->gt($today)) {
            throw ValidationException::withMessages(['from' => 'Selecione de 1 a 366 dias, sem datas futuras.']);
        }

        return [
            'from' => $start,
            'to' => $end,
            'previous_from' => $start->subDays($days),
            'previous_to' => $start->subSecond(),
            'days' => (int) $days,
            'environment' => $input['environment'] ?? 'production',
        ];
    }

    private function windowCount(string $table, array $dates, ?callable $scope = null): int
    {
        $q = DB::table($table)->whereBetween('created_at', $dates);
        if ($scope) $scope($q);

        return $q->count();
    }

    /** An eligible recurring subscription is paid through today and still renewable. */
    private function recurringQuery(string $environment)
    {
        return \App\Services\PlatformCommercialConsole::recurring($environment);
    }

    private function series(array $period): array
    {
        $monthly = $period['days'] > 90;
        $format = $monthly ? 'Y-m' : 'Y-m-d';
        $points = [];
        for ($day = $period['from']; $day->lte($period['to']); $day = $day->addDay()) {
            $key = $day->format($format);
            $points[$key] ??= ['date' => $key, 'companies' => 0, 'users' => 0,
                'vehicles' => 0, 'revenue_cents' => 0];
        }
        foreach (['tenants' => 'companies', 'users' => 'users', 'repasse_cases' => 'vehicles'] as $table => $metric) {
            $rows = DB::table($table)->when($table === 'repasse_cases', fn ($query) => $query->whereNull('admin_deleted_at'))
                ->whereBetween('created_at', [$period['from'], $period['to']])
                ->selectRaw('DATE(created_at) as metric_date, COUNT(*) as aggregate')
                ->groupByRaw('DATE(created_at)')->get();
            foreach ($rows as $row) {
                $key = substr((string) $row->metric_date, 0, $monthly ? 7 : 10);
                if (isset($points[$key])) $points[$key][$metric] += (int) $row->aggregate;
            }
        }
        $charges = \App\Services\PlatformCommercialConsole::charges($period['environment'])->where('c.status', 'approved')
            ->whereBetween('c.created_at', [$period['from'], $period['to']])
            ->selectRaw('DATE(c.created_at) as metric_date, SUM(c.amount_cents - c.refunded_cents) as aggregate')
            ->groupByRaw('DATE(c.created_at)')->get();
        foreach ($charges as $row) {
            $key = substr((string) $row->metric_date, 0, $monthly ? 7 : 10);
            if (isset($points[$key])) $points[$key]['revenue_cents'] += (int) $row->aggregate;
        }

        return array_values($points);
    }

    private function attention(string $environment): array
    {
        $alerts = [];
        $lastActivity = DB::table('users')
            ->selectRaw('tenant_id, MAX(last_activity) as last_activity')
            ->groupBy('tenant_id');
        $idle = DB::table('tenants as t')->leftJoinSub($lastActivity, 'u', 'u.tenant_id', '=', 't.id')
            ->where('t.is_active', true)->where('t.created_at', '<', now()->subDays(15))
            ->where(function ($q): void {
                $q->whereNull('u.last_activity')->orWhere('u.last_activity', '<', now()->subDays(15));
            })->orderBy('u.last_activity')->limit(5)
            ->get(['t.id', 't.name', 'u.last_activity']);
        foreach ($idle as $company) {
            $alerts[] = [
                'kind' => 'idle_company', 'severity' => 'warning', 'company_id' => (int) $company->id,
                'title' => 'Empresa sem atividade recente',
                'detail' => $company->name,
                'since' => $company->last_activity,
            ];
        }
        $expiring = $this->recurringQuery($environment)
            ->where('s.paid_until', '<=', now()->addDays(7))
            ->orderBy('s.paid_until')->limit(5)
            ->get(['t.id as company_id', 't.name', 's.paid_until']);
        foreach ($expiring as $row) {
            $alerts[] = [
                'kind' => 'subscription_expiring', 'severity' => 'warning',
                'company_id' => (int) $row->company_id,
                'title' => 'Assinatura próxima do vencimento',
                'detail' => $row->name,
                'since' => $row->paid_until,
            ];
        }

        return $alerts;
    }

    public function overview(Request $request): JsonResponse
    {
        $p = $this->filters($request);
        $current = [$p['from'], $p['to']];
        $previous = [$p['previous_from'], $p['previous_to']];
        $environment = $p['environment'];
        $charges = fn (array $window) => \App\Services\PlatformCommercialConsole::charges($environment)->where('c.status', 'approved')
            ->whereBetween('c.created_at', $window);
        $recurring = $this->recurringQuery($environment);
        $activeUsers = DB::table('users')->where('is_active', true)
            ->whereBetween('last_activity', $current)->count();
        $engagedCompanies = DB::table('users')->whereBetween('last_activity', $current)
            ->distinct()->count('tenant_id');
        $metrics = [
            'companies_total' => DB::table('tenants')->count(),
            'companies_active' => DB::table('tenants')->where('is_active', true)->count(),
            'companies_new' => $this->windowCount('tenants', $current),
            'companies_new_previous' => $this->windowCount('tenants', $previous),
            'users_total' => DB::table('users')->count(),
            'users_active' => $activeUsers,
            'users_new' => $this->windowCount('users', $current),
            'users_new_previous' => $this->windowCount('users', $previous),
            'companies_engaged' => $engagedCompanies,
            'vehicles_active' => DB::table('repasse_cases')->whereNull('admin_deleted_at')
                ->where('status', 'draft')->whereNull('sold_on')->count(),
            'vehicles_new' => $this->windowCount('repasse_cases', $current, fn ($q) => $q->whereNull('admin_deleted_at')),
            'vehicles_new_previous' => $this->windowCount('repasse_cases', $previous, fn ($q) => $q->whereNull('admin_deleted_at')),
            'vehicles_sold' => DB::table('repasse_cases')->whereNull('admin_deleted_at')->whereNotNull('sold_on')
                ->whereBetween('sold_on', [$p['from']->toDateString(), $p['to']->toDateString()])->count(),
            'subscriptions_recurring' => (clone $recurring)->count(),
            'mrr_cents' => (int) (clone $recurring)->sum('s.monthly_cents'),
            'revenue_cents' => (int) $charges($current)->sum(DB::raw('c.amount_cents - c.refunded_cents')),
            'revenue_previous_cents' => (int) $charges($previous)->sum(DB::raw('c.amount_cents - c.refunded_cents')),
            'charges_approved' => $charges($current)->count(),
            'refunds_recorded_cents' => (int)\App\Services\PlatformCommercialConsole::charges($environment)->whereBetween('c.created_at',$current)->sum('c.refunded_cents'),
            'charges_pending' => \App\Services\PlatformCommercialConsole::charges($environment)
                ->whereIn('c.status', ['pending', 'in_process'])
                ->whereBetween('c.created_at', $current)->count(),
        ];
        $plans = DB::table('tenants as t')
            ->leftJoin('saas_plans as p', 'p.id', '=', 't.saas_plan_id')
            ->selectRaw("COALESCE(p.name, CASE WHEN t.saas_managed = 0 THEN 'Legado' ELSE 'Gratuito (base)' END) as name, COUNT(*) as companies")
            ->groupByRaw("COALESCE(p.name, CASE WHEN t.saas_managed = 0 THEN 'Legado' ELSE 'Gratuito (base)' END)")
            ->orderByDesc('companies')->get();

        return response()->json([
            'period' => [
                'from' => $p['from']->toDateString(), 'to' => $p['to']->toDateString(),
                'days' => $p['days'], 'environment' => $environment,
                'generated_at' => now()->toIso8601String(),
            ],
            'metrics' => $metrics,
            'series' => $this->series($p),
            'plans' => $plans,
            'attention' => $this->attention($environment),
            'definitions' => [
                'mrr' => 'Soma das mensalidades de uma assinatura renovável e vigente por empresa. Não é receita recebida.',
                'revenue' => 'Cobranças aprovadas registradas no período menos estornos nelas registrados, conforme ambiente selecionado.',
                'users_active' => 'Contas ativas cuja última atividade registrada ocorreu no período. Não recompõe DAU/MAU históricos.',
                'plans' => 'Distribuição por plano base cadastrado. Não representa necessariamente o plano pago efetivo.',
            ],
        ])->header('Cache-Control', 'no-store, private');
    }

    public function drilldown(\App\Http\Requests\Platform\AnalyticsDrilldownRequest $request): JsonResponse
    {
        $v = $request->validated();
        $p = $this->filters($request);
        $metric = $v['metric'];
        $window = [$p['from'], $p['to']];
        $resource = str_starts_with($metric, 'companies_') ? 'companies' : (str_starts_with($metric, 'users_') ? 'users' : 'vehicles');
        $scope = ['companies' => 'companies.read', 'users' => 'identities.read', 'vehicles' => 'vehicles.read'][$resource];
        abort_unless(in_array($scope, \App\Services\PlatformScopes::keys((int) $request->user('api')->id), true), 403);
        // Same predicates as overview; no emails, plates, photos, financial records or private payloads.
        $q = match ($resource) {
            'companies' => DB::table('tenants')->select('id', 'name', 'created_at', 'is_active'),
            'users' => DB::table('users')->select('id', 'name', 'tenant_id', 'created_at', 'last_activity', 'is_active'),
            'vehicles' => DB::table('repasse_cases')->whereNull('admin_deleted_at')->select('id', 'tenant_id', 'title as name', 'created_at', 'sold_on', 'status'),
        };
        match ($metric) {
            'companies_active' => $q->where('is_active', true),
            'companies_new', 'users_new', 'vehicles_new' => $q->whereBetween('created_at', $window),
            'users_active' => $q->where('is_active', true)->whereBetween('last_activity', $window),
            'vehicles_active' => $q->where('status', 'draft')->whereNull('sold_on'),
            'vehicles_sold' => $q->whereNotNull('sold_on')->whereBetween('sold_on', [$p['from']->toDateString(), $p['to']->toDateString()]),
            default => $q,
        };

        return response()->json([
            'metric' => $metric, 'resource' => $resource,
            'period' => ['from' => $p['from']->toDateString(), 'to' => $p['to']->toDateString()],
            'items' => $q->orderByDesc('created_at')->orderByDesc('id')->paginate($v['per_page'] ?? 25),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function company(Request $request, int $company): JsonResponse
    {
        $p = $this->filters($request);
        $tenant = DB::table('tenants')->where('id', $company)
            ->first(['id', 'name', 'slug', 'is_active', 'saas_managed', 'saas_plan_id', 'created_at']);
        abort_unless($tenant, 404);
        $users = DB::table('users')->where('tenant_id', $company);
        $members = DB::table('workspace_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.tenant_id', $company)->where('m.state', 'active')->whereNull('m.revoked_at')
            ->where('u.is_active', true)->whereNull('u.privacy_closed_at');
        $vehicles = DB::table('repasse_cases')->where('tenant_id', $company)->whereNull('admin_deleted_at');
        $vehicleList = DB::table('repasse_cases as v')
            ->where('v.tenant_id', $company)->whereNull('v.admin_deleted_at')
            ->select([
                'v.id', 'v.title', 'v.status', 'v.plate', 'v.brand', 'v.model',
                'v.model_year', 'v.sold_on', 'v.created_at',
            ])->selectSub(
                DB::table('repasse_case_evidence as photo')
                    ->whereColumn('photo.repasse_case_id', 'v.id')->where('photo.tenant_id', $company)
                    ->whereNull('photo.archived_at')->where('photo.mime', 'like', 'image/%')
                    ->where(function ($type): void {
                        $type->where('photo.document_type', 'foto_veiculo')->orWhereNull('photo.document_type');
                    })->orderByDesc('photo.is_cover')->orderByDesc('photo.id')->limit(1)->select('photo.id'),
                'image_document_id'
            )->orderByDesc('v.updated_at')->orderByDesc('v.id')->limit(100)->get();
        $subscription = DB::table('saas_subscriptions')->where('tenant_id', $company)
            ->where('environment', 'production')->orderByDesc('created_at')->first([
                'id', 'status', 'plan_id', 'monthly_cents', 'paid_until', 'environment',
            ]);
        $paid = $this->recurringQuery('production')->where('s.tenant_id', $company)->first([
            's.id', 's.plan_id', 's.monthly_cents', 's.paid_until',
        ]);
        $plan = \App\Services\CompanyPlan::forTenant($company,true);
        $maxPhotos = (int) DB::table('repasse_case_evidence')->where('tenant_id', $company)
            ->where('document_type', 'foto_veiculo')->where('mime', 'like', 'image/%')
            ->whereNull('archived_at')->selectRaw('repasse_case_id, COUNT(*) as total')
            ->groupBy('repasse_case_id')->orderByDesc('total')->first()?->total;
        $charges = DB::table('saas_charges')->where('tenant_id', $company)
            ->where('environment', 'production')->where('status', 'approved')
            ->whereBetween('created_at', [$p['from'], $p['to']]);
        return response()->json([
            'company' => $tenant,
            'period' => ['from' => $p['from']->toDateString(), 'to' => $p['to']->toDateString()],
            'usage' => [
                'users_total' => (clone $users)->count(),
                'memberships_active' => (clone $members)->distinct()->count('m.user_id'),
                'memberships_secondary' => (clone $members)->whereColumn('u.tenant_id', '!=', 'm.tenant_id')->distinct()->count('m.user_id'),
                'workspace_kind' => DB::table('workspace_profiles')->where('tenant_id', $company)->value('kind') ?? 'legacy',
                'users_active' => (clone $users)->where('is_active', true)
                    ->whereBetween('last_activity', [$p['from'], $p['to']])->count(),
                'last_activity' => (clone $users)->max('last_activity'),
                'vehicles_total' => (clone $vehicles)->count(),
                'vehicles_active' => (clone $vehicles)->where('status', 'draft')
                    ->whereNull('sold_on')->count(),
                'vehicles_sold' => (clone $vehicles)->whereNotNull('sold_on')->count(),
                'max_photos_per_vehicle' => $maxPhotos,
            ],
            'vehicles' => $vehicleList,
            'billing' => [
                'plan' => $plan, 'legacy' => ! (bool) $tenant->saas_managed,
                'latest_subscription' => $subscription,
                'recurring_cents' => $paid ? (int) $paid->monthly_cents : 0,
                'received_cents' => (int) (clone $charges)->sum(DB::raw('amount_cents - refunded_cents')),
                'charges_approved' => (clone $charges)->count(),
                'environment' => 'production',
            ],
        ])->header('Cache-Control', 'no-store, private');
    }
}

