<?php

namespace App\Services;

use App\Support\TenantDB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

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

    /**
     * Registra a baixa declarativa integral dos valores comerciais informados.
     *
     * Isso não representa pagamento bancário: apenas registra no livro
     * declarativo que a compra/venda foi informada com valor e data. A rotina
     * é idempotente por veículo e fonte, preserva estornos e nunca completa
     * silenciosamente uma baixa parcial já existente.
     */
    public function settleDeclaredProfile(
        int $case,
        object $vehicle,
        int $actor,
        ?array $onlySources = null,
        bool $forceAfterReversal = false,
    ): array
    {
        $created = [];
        $sources = [
            'purchase' => [
                'amount_cents' => $vehicle->purchase_amount_cents ?? null,
                'effective_on' => $vehicle->purchased_on ?? null,
            ],
            'sale' => [
                'amount_cents' => $vehicle->sale_amount_cents ?? null,
                'effective_on' => $vehicle->sold_on ?? null,
            ],
        ];
        if ($onlySources !== null) {
            $sources = array_intersect_key($sources, array_flip($onlySources));
        }

        foreach ($sources as $source => $profile) {
            $amount = $profile['amount_cents'] === null
                ? null : (int) $profile['amount_cents'];
            $effectiveOn = $profile['effective_on'];
            if ($amount === null || $amount <= 0 || $effectiveOn === null || $effectiveOn === '') {
                continue;
            }

            $history = self::movements($case, $source)
                ->lockForUpdate()
                ->get(['id', 'amount_cents', 'reversed_at']);
            $active = $history->whereNull('reversed_at');
            if ((int) $active->sum('amount_cents') > 0) {
                continue;
            }
            // Um estorno explícito é uma decisão operacional. Não recriar a
            // baixa apenas porque a tela foi aberta ou atualizada; a nova
            // baixa só pode nascer após uma alteração real do perfil.
            if (!$forceAfterReversal && $history->isNotEmpty()) {
                continue;
            }

            $requestKey = (string) Str::uuid();
            $intentHash = hash('sha256', json_encode([
                'case' => $case,
                'source' => $source,
                'amount_cents' => $amount,
                'effective_on' => $effectiveOn,
                'automatic' => true,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            $movementId = TenantDB::table('vehicle_cash_movements')->insertGetId([
                'repasse_case_id' => $case,
                'entry_id' => null,
                'source' => $source,
                'kind' => $source === 'sale' ? 'income' : 'expense',
                'amount_cents' => $amount,
                'effective_on' => $effectiveOn,
                'original_due_on' => null,
                'request_key' => $requestKey,
                'intent_sha256' => $intentHash,
                'created_by' => $actor,
                'counterparty_user_id' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            TenantDB::table('repasse_case_events')->insert([
                'repasse_case_id' => $case,
                'actor_user_id' => $actor,
                'event_type' => 'vehicle_profile_cash_recorded',
                'details' => json_encode([
                    'source' => $source,
                    'amount_cents' => $amount,
                    'effective_on' => $effectiveOn,
                    'automatic' => true,
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);

            $created[] = [
                'id' => (int) $movementId,
                'source' => $source,
                'amount_cents' => $amount,
            ];
        }

        return $created;
    }

    /**
     * Cash remains declarative: profile values are recognized only through
     * the explicit automatic settlement routine, never as bank balance.
     */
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
