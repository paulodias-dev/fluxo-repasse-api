<?php
namespace App\Http\Controllers\Api\V1;
use App\Http\Controllers\Controller;
use App\Http\Requests\ExpenseCategoriesRequest;
use App\Support\TenantDB;
use App\Support\TenantContext;
use App\Services\VehicleCashLedger;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
final class NativeBiController extends Controller
{
    public function show(ExpenseCategoriesRequest $request): JsonResponse
    {
        $p = $request->validated();
        $money = TenantDB::table('repasse_case_financial_entries')->whereNull('voided_at')->where('status','realized')
            ->select('repasse_case_id')->selectRaw("SUM(CASE WHEN kind = 'expense' THEN amount_cents ELSE 0 END) AS expenses, SUM(CASE WHEN kind = 'income' THEN amount_cents ELSE 0 END) AS income")
            ->groupBy('repasse_case_id');
        $sold = TenantDB::table('repasse_cases as c')->whereNull('c.admin_deleted_at')->whereBetween('c.sold_on', [$p['from'], $p['to']])
            ->leftJoinSub($money,'m',fn ($join) => $join->on('m.repasse_case_id','=','c.id'))
            ->select('c.id','c.vehicle_type','c.purchased_on','c.sold_on','c.purchase_amount_cents','c.sale_amount_cents','m.expenses','m.income');
        $types = []; $count = 0; $known = 0; $profit = 0; $cost = 0; $saleRevenue = 0; $days = 0; $dated = 0; $profitable = 0; $loss = 0; $even = 0;
        $sold->chunkById(500, function ($rows) use (&$types,&$count,&$known,&$profit,&$cost,&$saleRevenue,&$days,&$dated,&$profitable,&$loss,&$even): void {
            foreach ($rows as $v) {
                $count++; $type = in_array($v->vehicle_type,['cars','motorcycles','trucks'],true) ? $v->vehicle_type : 'other';
                $types[$type] ??= ['type'=>$type,'sold_count'=>0,'known_count'=>0,'result_cents'=>0,'cost_cents'=>0,'sale_revenue_cents'=>0];
                $types[$type]['sold_count']++;
                if ($v->purchased_on && $v->purchased_on <= $v->sold_on) {
                    $days += (int) CarbonImmutable::parse($v->purchased_on)->diffInDays(CarbonImmutable::parse($v->sold_on)); $dated++;
                }
                if ($v->purchase_amount_cents === null || $v->sale_amount_cents === null) { continue; }
                $c = (int) $v->purchase_amount_cents + (int) $v->expenses;
                $result = (int) $v->sale_amount_cents + (int) $v->income - $c;
                $known++; $profit += $result; $cost += $c; $saleRevenue += (int) $v->sale_amount_cents;
                if ($result > 0) { $profitable++; } elseif ($result < 0) { $loss++; } else { $even++; }
                $types[$type]['known_count']++; $types[$type]['result_cents'] += $result; $types[$type]['cost_cents'] += $c; $types[$type]['sale_revenue_cents'] += (int) $v->sale_amount_cents;
            }
        }, 'c.id', 'id');
        $settlements = null;
        // Legacy settlement detail is not part of the secondary pilot allowlist.
        $actor = Auth::guard('api')->user();
        if ((int) $actor->tenant_id === TenantContext::requireId() && $actor->hasPermission('repasse.manage')) {
            $payments = TenantDB::table('repasse_settlement_payments')->whereNull('voided_at')
                ->select('line_id')->selectRaw('SUM(amount_cents) AS paid_cents')->groupBy('line_id');
            $rows = TenantDB::table('repasse_settlement_lines as l')
                ->join('repasse_settlements as s','s.id','=','l.settlement_id')
                ->join('repasse_cases as c','c.id','=','s.repasse_case_id')
                ->leftJoinSub($payments,'p',fn($join)=>$join->on('p.line_id','=','l.id'))
                ->where('s.status','approved')->whereNull('c.admin_deleted_at')->whereBetween('c.sold_on',[$p['from'],$p['to']])
                ->select('l.beneficiary_party_id','l.beneficiary_name')->selectRaw('SUM(l.amount_cents) AS approved_cents, SUM(COALESCE(p.paid_cents, 0)) AS paid_cents')
                ->groupBy('l.beneficiary_party_id','l.beneficiary_name')->orderBy('l.beneficiary_party_id')->get();
            $settlements = $rows->map(fn($v)=>['party_id'=>(int)$v->beneficiary_party_id,'name'=>$v->beneficiary_name,'approved_cents'=>(int)$v->approved_cents,'paid_cents'=>(int)$v->paid_cents,'remaining_cents'=>(int)$v->approved_cents-(int)$v->paid_cents])->values();
        }
        foreach ($types as &$segment) {
            $segment['roi_bps'] = self::ratio($segment['result_cents'], $segment['cost_cents']);
            $segment['sale_margin_bps'] = self::ratio($segment['result_cents'], $segment['sale_revenue_cents']);
        }
        unset($segment);

        // A different measurement: operational entries by effective date, not sale cohort.
        // Exclude logically removed vehicles; no shared/granted rows or society contributions.
        $entries = TenantDB::table('repasse_case_financial_entries as e')
            ->join('repasse_cases as c', 'c.id', '=', 'e.repasse_case_id')
            ->whereNull('c.admin_deleted_at')->whereNull('e.voided_at')
            ->whereBetween('e.effective_on', [$p['from'], $p['to']]);
        $totals = ['expense_realized_cents'=>0, 'expense_planned_cents'=>0, 'income_realized_cents'=>0, 'income_planned_cents'=>0];
        foreach ((clone $entries)->select('e.kind','e.status')->selectRaw('SUM(e.amount_cents) AS total')->groupBy('e.kind','e.status')->get() as $row) {
            $key = $row->kind.'_'.$row->status.'_cents';
            if (array_key_exists($key, $totals)) $totals[$key] = (int) $row->total;
        }
        $categories = (clone $entries)->where('e.kind','expense')->where('e.status','realized')
            ->select('e.category')->selectRaw('SUM(e.amount_cents) AS total_cents')
            ->groupBy('e.category')->orderByDesc('total_cents')->orderBy('e.category')->limit(20)->get()
            ->map(fn ($row) => ['category'=>(string) $row->category, 'total_cents'=>(int) $row->total_cents])->values();
        $categoryRemainder = $totals['expense_realized_cents'] - $categories->sum('total_cents');
        return response()->json(['data'=>[
            'from'=>$p['from'],'to'=>$p['to'],'sold_count'=>$count,'known_count'=>$known,'dated_count'=>$dated,
            'result_cents'=>$profit,'cost_cents'=>$cost,'sale_revenue_cents'=>$saleRevenue,
            'roi_bps'=>self::ratio($profit,$cost),'sale_margin_bps'=>self::ratio($profit,$saleRevenue),
            'unknown_count'=>$count-$known,'profitable_count'=>$profitable,'loss_count'=>$loss,'break_even_count'=>$even,
            'average_result_cents'=>$known ? (int) round($profit/$known) : null,'average_stock_days'=>$dated ? round($days/$dated,1) : null,
            'segments'=>array_values($types),'settlements'=>$settlements,
            'period_entries'=>$totals,'expense_categories'=>$categories,'other_expense_categories_cents'=>$categoryRemainder,
            'period_cash'=>app(VehicleCashLedger::class)->overview(null,$p['from'],$p['to']),
            'scope'=>['sale_cohort'=>'dated_sales_lifetime_realized_costs','entries'=>'effective_on_excludes_purchase_sale_profile','cash'=>'declared_effective_date','shared_incoming_included'=>false,'payment_executed'=>false],
        ]])->header('Cache-Control','no-store, private');
    }
    public function export(ExpenseCategoriesRequest $request): Response
    {
        $data = $this->show($request)->getData(true)['data'];
        $stream = fopen('php://temp', 'w+b');
        try {
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, ['grupo', 'indicador', 'valor', 'unidade'], ';', '"', '');
            $row = static function (string $group, string $key, int|float|string|null $value, string $unit) use ($stream): void {
                fputcsv($stream, [$group, $key, $value ?? '', $unit], ';', '"', '');
            };
            $row('periodo', 'inicio', $data['from'], 'data');
            $row('periodo', 'fim', $data['to'], 'data');
            foreach (['sold_count', 'known_count', 'unknown_count', 'dated_count', 'profitable_count', 'loss_count', 'break_even_count'] as $key) {
                $row('vendas_datadas', $key, $data[$key], 'quantidade');
            }
            foreach (['cost_cents', 'result_cents', 'sale_revenue_cents', 'average_result_cents'] as $key) {
                $row('vendas_datadas', $key, $data['known_count'] > 0 ? $data[$key] : null, 'centavos');
            }
            foreach (['roi_bps', 'sale_margin_bps'] as $key) {
                $row('vendas_datadas', $key, $data[$key], 'bps');
            }
            $row('vendas_datadas', 'average_stock_days', $data['average_stock_days'], 'dias');
            foreach ($data['segments'] as $segment) {
                $group = 'segmento_'.$segment['type'];
                foreach (['sold_count', 'known_count'] as $key) $row($group, $key, $segment[$key], 'quantidade');
                foreach (['cost_cents', 'result_cents', 'sale_revenue_cents'] as $key) $row($group, $key, $segment['known_count'] > 0 ? $segment[$key] : null, 'centavos');
                foreach (['roi_bps', 'sale_margin_bps'] as $key) $row($group, $key, $segment[$key], 'bps');
            }
            foreach (['period_entries' => 'lancamentos', 'period_cash' => 'caixa_declarado'] as $source => $group) {
                foreach ($data[$source] as $key => $value) $row($group, $key, $value, 'centavos');
            }
            foreach ($data['expense_categories'] as $category) {
                // Spreadsheet formula injection: control characters and leading whitespace cannot hide a formula.
                $label = preg_replace('/[\p{C}\r\n\t]/u', ' ', $category['category']) ?? '';
                $label = preg_replace('/^\s+/u', '', $label) ?? '';
                if (preg_match('/^[=+@-]/u', $label)) $label = "'".$label;
                $row('categorias_realizadas', $label, $category['total_cents'], 'centavos');
            }
            $row('categorias_realizadas', 'Demais categorias (agregado)', $data['other_expense_categories_cents'], 'centavos');
            rewind($stream);
            $csv = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }

        // Deliberately excludes individual settlement names, PII and documents.
        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="fluxo-repasse-relatorio-'.$data['from'].'-'.$data['to'].'.csv"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private static function ratio(int $result, int $base): ?int
    {
        return $base > 0 ? (int) round($result / $base * 10000) : null;
    }
}
