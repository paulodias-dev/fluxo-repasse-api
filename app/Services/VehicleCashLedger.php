<?php

namespace App\Services;

use App\Support\TenantDB;
use Illuminate\Validation\ValidationException;

final class VehicleCashLedger
{
    public static function movements(int $case, string $source, ?int $entry = null)
    {
        return TenantDB::table('vehicle_cash_movements')->where('repasse_case_id', $case)
            ->where('source', $source)->where('entry_id', $entry);
    }

    public static function assertNoActive(int $case, int $entry): void
    {
        if (self::movements($case, 'entry', $entry)->whereNull('reversed_at')->exists()) {
            throw ValidationException::withMessages(['entry' => 'Estorne as baixas financeiras antes de cancelar ou retificar.']);
        }
    }

    public static function assertNoHistory(int $case, int $entry): void
    {
        if (self::movements($case, 'entry', $entry)->exists()) {
            throw ValidationException::withMessages(['entry' => 'Utilize a baixa financeira para este lançamento.']);
        }
    }

    public static function assertProfileChange(int $case, array $fields): void
    {
        foreach (['purchase' => ['purchase_amount_cents','purchased_on'], 'sale' => ['sale_amount_cents','sold_on']] as $source => $keys) {
            if (array_intersect($fields, $keys) && self::movements($case, $source)->whereNull('reversed_at')->exists()) {
                throw ValidationException::withMessages(['amount_cents' => 'Estorne as baixas de compra ou venda antes de alterar os valores ou datas.']);
            }
        }
    }

    /** Cash is explicitly declared, never inferred from a purchase/sale date. */
    public function overview(?int $case, ?string $from, ?string $to): array
    {
        $cash = TenantDB::table('vehicle_cash_movements as m')->join('repasse_cases as c', 'c.id', '=', 'm.repasse_case_id')
            ->whereNull('c.admin_deleted_at')->whereNull('m.reversed_at');
        $legacy = TenantDB::table('repasse_case_financial_entries as e')->join('repasse_cases as c', 'c.id', '=', 'e.repasse_case_id')
            ->whereNull('c.admin_deleted_at')->whereNull('e.voided_at')->where('e.status', 'realized')
            ->whereNotNull('e.effective_on')->whereNotExists(function ($q): void {
                $q->selectRaw('1')->from('vehicle_cash_movements as m')
                    ->whereColumn('m.tenant_id','e.tenant_id')->whereColumn('m.entry_id','e.id')->where('m.source','entry');
            });
        if ($case !== null) { $cash->where('m.repasse_case_id',$case); $legacy->where('e.repasse_case_id',$case); }
        foreach (['from'=>$from,'to'=>$to] as $key=>$date) {
            if ($date !== null) { $op=$key==='from'?'>=':'<='; $cash->where('m.effective_on',$op,$date); $legacy->where('e.effective_on',$op,$date); }
        }
        $rows = $cash->selectRaw("m.source, m.kind, SUM(m.amount_cents) AS total")->groupBy('m.source','m.kind')->get();
        $result = ['entry_income_cents'=>0,'entry_expense_cents'=>0,'purchase_paid_cents'=>0,'sale_received_cents'=>0,'legacy_income_cents'=>0,'legacy_expense_cents'=>0];
        foreach ($rows as $row) {
            $key = $row->source === 'entry' ? 'entry_'.$row->kind.'_cents' : ($row->source==='purchase'?'purchase_paid_cents':'sale_received_cents');
            $result[$key]=(int)$row->total;
        }
        foreach ($legacy->selectRaw('e.kind, SUM(e.amount_cents) AS total')->groupBy('e.kind')->get() as $row) $result['legacy_'.$row->kind.'_cents']=(int)$row->total;
        $result['income_cents']=$result['entry_income_cents']+$result['legacy_income_cents']+$result['sale_received_cents'];
        $result['expense_cents']=$result['entry_expense_cents']+$result['legacy_expense_cents']+$result['purchase_paid_cents'];
        $result['net_cents']=$result['income_cents']-$result['expense_cents'];
        return $result;
    }
}
