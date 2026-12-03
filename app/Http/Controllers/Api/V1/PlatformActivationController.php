<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Cohort reconstructed from persisted backend facts, not client analytics. */
final class PlatformActivationController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $input = $request->validate(['days' => ['sometimes', 'integer', 'in:7,30,90']]);
        $days = (int) ($input['days'] ?? 30);
        $end = now();
        $start = $end->copy()->startOfDay()->subDays($days - 1);
        // One earliest self-registration per original workspace; invitations, seeders
        // and newly created secondary workspaces are not self-registration cohorts.
        $first = DB::table('auth_security_events')->whereIn('event_type', ['account_registered', 'account_registered_social'])
            ->whereNotNull('tenant_id')->select('tenant_id')->selectRaw('MIN(id) as event_id')->groupBy('tenant_id');
        $cohort = DB::query()->fromSub($first, 'first_registration')->join('auth_security_events as e', 'e.id', '=', 'first_registration.event_id')
            ->whereBetween('e.created_at', [$start, $end])
            ->select('e.tenant_id', 'e.created_at as registered_at', 'e.event_type');
        $rows = DB::query()->fromSub($cohort, 'c');
        $metrics = [];
        $observed = [];
        foreach (['all' => null, 'email' => 'account_registered', 'social' => 'account_registered_social'] as $source => $event) {
            $q = (clone $rows)->when($event !== null, fn ($query) => $query->where('c.event_type', $event));
            $count = (clone $q)->count();
            $exists = function (string $table, callable $filter) use ($q, $end): int {
                return (clone $q)->whereExists(function ($sub) use ($table, $filter, $end): void {
                    $time=$table==='activation_milestones'?'fact.occurred_at':'fact.created_at';
                    $sub->selectRaw('1')->from($table.' as fact')->whereColumn('fact.tenant_id', 'c.tenant_id')
                        ->whereColumn($time, '>=', 'c.registered_at')->where($time, '<=', $end);
                    $filter($sub);
                })->count();
            };
            $observed[$source]=['registered'=>$count];
            foreach(\App\Services\ActivationMilestones::EVENTS as $name){
                $observed[$source][$name]=$exists('activation_milestones',fn($sub)=>$sub->where('fact.event',$name));
            }
            $metrics[$source] = ['registered' => $count,
                'vehicle_recorded' => $exists('repasse_cases', fn ($sub) => $sub->whereNull('fact.admin_deleted_at')),
                'expense_recorded' => $exists('repasse_case_financial_entries', fn ($sub) => $sub->where('fact.kind', 'expense')->whereNull('fact.voided_at')->whereExists(fn($v)=>$v->selectRaw('1')->from('repasse_cases as vehicle')->whereColumn('vehicle.id','fact.repasse_case_id')->whereColumn('vehicle.tenant_id','fact.tenant_id')->whereNull('vehicle.admin_deleted_at'))),
                'checkout_created' => $exists('saas_subscriptions', fn ($sub) => $sub->where('fact.environment', 'production')),
                'payment_approved' => $exists('saas_charges', fn ($sub) => $sub->where('fact.environment', 'production')->where('fact.status', 'approved')->whereColumn('fact.refunded_cents', '<', 'fact.amount_cents'))];
        }
        return response()->json(['data' => ['from' => $start->toIso8601String(), 'as_of' => $end->toIso8601String(),
            'days' => $days, 'cohort' => $metrics, 'observed_milestones'=>$observed,
            'instrumentation_started_at'=>DB::table('activation_milestones')->min('occurred_at'),
            'definition' => 'Espaços de origem com evento persistido de autocadastro no período; marcos distintos por espaço, observados até a consulta. Não é funil sequencial; exclui testes, convites, espaços secundários e registros sem evento de origem. Estornos/exclusões podem alterar a leitura.']])
            ->header('Cache-Control', 'no-store, private');
    }
}
