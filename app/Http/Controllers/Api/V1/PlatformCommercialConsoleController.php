<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Platform\CommercialConsoleRequest;
use App\Services\PlatformClientDirectory;
use App\Services\PlatformCommercialConsole as Commercial;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PlatformCommercialConsoleController
{
    private function reply(mixed $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'no-store, private');
    }

    public function summary(CommercialConsoleRequest $request): JsonResponse
    {
        $v = $request->filters();
        $environment = $v['environment'] ?? 'production';
        $v += ['from' => now()->subDays(29)->toDateString(), 'to' => now()->toDateString()];
        $recurring = Commercial::recurring($environment);
        $charges = Commercial::window(Commercial::charges($environment), $v, 'c.created_at');
        $approved = (clone $charges)->where('c.status', 'approved');
        $accounts = Commercial::accounts();

        return $this->reply([
            'environment' => $environment, 'from' => $v['from'], 'to' => $v['to'],
            'as_of' => now()->toIso8601String(),
            'metrics' => [
                'mrr_cents' => (int) (clone $recurring)->sum('s.monthly_cents'),
                'recurring' => (clone $recurring)->count(),
                'expiring' => (clone $recurring)->where('s.paid_until', '<=', now()->addDays(7))->count(),
                'revenue_cents' => (int) (clone $approved)->sum(DB::raw('c.amount_cents - c.refunded_cents')),
                'approved' => (clone $approved)->count(),
                'pending' => (clone $charges)->whereIn('c.status', ['pending', 'in_process'])->count(),
                'refunds_cents' => (int) (clone $charges)->sum('c.refunded_cents'),
                'idle' => Commercial::segment(clone $accounts, 'idle')->count(),
                'conversion' => Commercial::segment(clone $accounts, 'conversion')->count(),
                'quota' => Commercial::segment(clone $accounts, 'quota')->count(),
            ],
            'subscription_statuses' => DB::table('saas_subscriptions')->where('environment', $environment)
                ->select('status')->selectRaw('COUNT(*) AS total')->groupBy('status')->orderByDesc('total')->get(),
            'charge_statuses' => (clone $charges)->selectRaw("CASE WHEN c.status IN ('pending','in_process') THEN 'pending' ELSE c.status END AS status, COUNT(*) AS total")
                ->groupByRaw("CASE WHEN c.status IN ('pending','in_process') THEN 'pending' ELSE c.status END")->orderByDesc('total')->get(),
        ]);
    }

    public function subscriptions(CommercialConsoleRequest $request): JsonResponse
    {
        $v = $request->filters();
        $environment = $v['environment'] ?? 'production';
        $status = $v['status'] ?? null;
        if ($status !== null && ! in_array($status, ['recurring', 'expiring', 'expired', 'pending', 'authorized', 'active', 'paused', 'cancelled', 'superseded', 'conflict'], true)) {
            throw ValidationException::withMessages(['status' => 'Situação de assinatura inválida.']);
        }
        $q = in_array($status, ['recurring', 'expiring'], true)
            ? Commercial::recurring($environment)
            : DB::table('saas_subscriptions as s')->join('tenants as t', 't.id', '=', 's.tenant_id')->where('s.environment', $environment);
        if ($status === 'expiring') {
            $q->where('s.paid_until', '<=', now()->addDays(7));
        } elseif ($status !== null && $status !== 'recurring') {
            $q->where('s.status', $status);
        }
        if (isset($v['channel'])) {
            $q->where('s.channel', $v['channel']);
        }
        Commercial::window($q, $v, 's.created_at');
        PlatformClientDirectory::search($q, trim($v['search'] ?? ''), ['t.name', 's.id']);
        $q->leftJoin('saas_plans as p', 'p.id', '=', 's.plan_id')
            ->select('s.id', 's.tenant_id', 't.name as company_name', 's.status', 's.environment', 's.channel', 's.billing_period', 's.monthly_cents', 's.contract_cents', 's.paid_until', 's.cancelled_at', 's.created_at')
            ->selectRaw('COALESCE(s.plan_name_snapshot,p.name) AS plan_name');

        return $this->reply($q->orderByDesc('s.created_at')->orderByDesc('s.id')->paginate($v['per_page'] ?? 25));
    }

    public function charges(CommercialConsoleRequest $request): JsonResponse
    {
        $v = $request->filters();
        $q = Commercial::charges($v['environment'] ?? 'production');
        if (isset($v['status'])) {
            if (! in_array($v['status'], ['pending', 'in_process', 'approved', 'rejected', 'refunded', 'charged_back', 'cancelled', 'authorized', 'in_mediation'], true)) {
                throw ValidationException::withMessages(['status' => 'Situação de cobrança inválida.']);
            }
            $q->whereIn('c.status', $v['status'] === 'pending' ? ['pending', 'in_process'] : [$v['status']]);
        }
        if (isset($v['channel'])) {
            $q->where('s.channel', $v['channel']);
        }
        Commercial::window($q, $v, 'c.created_at');
        PlatformClientDirectory::search($q, trim($v['search'] ?? ''), ['t.name', 'c.subscription_id', 'c.invoice_id']);
        // Do not expose checkout URLs, provider credentials or store references.
        return $this->reply($q->select('c.id', 'c.tenant_id', 't.name as company_name', 'c.subscription_id', 'c.invoice_id', 'c.status', 'c.environment', 's.channel', 'c.amount_cents', 'c.refunded_cents', 'c.paid_until', 'c.created_at', 'c.updated_at')
            ->orderByDesc('c.created_at')->orderByDesc('c.id')->paginate($v['per_page'] ?? 25));
    }

    public function accounts(CommercialConsoleRequest $request): JsonResponse
    {
        $v = $request->filters();
        $q = Commercial::segment(Commercial::accounts(), $v['segment'] ?? '');
        PlatformClientDirectory::search($q, trim($v['search'] ?? ''), ['name']);

        return $this->reply($q->orderByDesc('created_at')->orderByDesc('id')->paginate($v['per_page'] ?? 25));
    }
}
