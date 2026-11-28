<?php

namespace App\Services;

use App\Support\TenantDB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Optional operational history, not a second financial ledger.
 * Every record belongs to exactly one REALIZED expense in the existing
 * finance workspace. Voided/replaced expenses are excluded automatically.
 */
final class VehicleFuelTracking
{
    private function activeRows(int $case)
    {
        return TenantDB::table('repasse_case_fuel_records as f')
            ->join('repasse_case_financial_entries as e',
                'e.id', '=', 'f.financial_entry_id')
            ->where('f.repasse_case_id', $case)
            ->whereColumn('e.repasse_case_id', 'f.repasse_case_id')
            ->whereNull('e.voided_at')
            ->where('e.kind', 'expense')->where('e.status', 'realized')
            ->select('f.id', 'f.financial_entry_id', 'f.odometer_km',
                'f.volume_ml', 'f.full_tank', 'e.effective_on',
                'e.amount_cents', 'e.description')
            ->orderBy('e.effective_on')->orderBy('f.id')->get();
    }

    /** Prevent old/backdated corrections from making the odometer go backwards. */
    public function validateReading(
        int $case,
        object $vehicle,
        array $fuel,
        string $date,
        ?int $ignoreId = null,
    ): void {
        if (in_array($vehicle->fuel_type, ['eletrico', 'gnv'], true)) {
            throw ValidationException::withMessages([
                'fuel' => 'Consumo em litros não é aplicável a veículos elétricos ou abastecimentos GNV.',
            ]);
        }
        $start = $vehicle->odometer_at_purchase_km;
        if ($start !== null && $fuel['odometer_km'] < (int) $start) {
            throw ValidationException::withMessages([
                'fuel.odometer_km' => 'A quilometragem não pode ser menor que a da compra.',
            ]);
        }
        if ($date > now()->toDateString()) {
            throw ValidationException::withMessages([
                'effective_on' => 'O abastecimento realizado não pode ter data futura.',
            ]);
        }
        if ($vehicle->purchased_on !== null && $date < $vehicle->purchased_on) {
            throw ValidationException::withMessages([
                'effective_on' => 'O abastecimento não pode anteceder a compra do veículo.',
            ]);
        }

        $rows = $this->activeRows($case);
        $before = null;
        $after = null;
        foreach ($rows as $row) {
            if ($ignoreId !== null && (int) $row->id === $ignoreId) {
                continue;
            }
            // New records are placed after existing rows of the same day.
            $earlier = $row->effective_on < $date
                || ($row->effective_on === $date
                    && ($ignoreId === null || (int) $row->id < $ignoreId));
            if ($earlier) {
                $before = $row;
            } elseif ($after === null) {
                $after = $row;
            }
        }
        if (($before !== null && $fuel['odometer_km'] < (int) $before->odometer_km)
            || ($after !== null && $fuel['odometer_km'] > (int) $after->odometer_km)) {
            throw ValidationException::withMessages([
                'fuel.odometer_km' => 'Leitura incompatível com os abastecimentos já registrados.',
            ]);
        }
    }

    /** Changing acquisition details must never contradict logged readings. */
    public function validateVehicleProfileChange(int $case, object $vehicle, array $changes): void
    {
        if (! array_intersect(
            array_keys($changes),
            ['odometer_at_purchase_km', 'fuel_type', 'purchased_on'],
        )) {
            return;
        }
        $rows = $this->activeRows($case);
        if ($rows->isEmpty()) {
            return;
        }
        $km = array_key_exists('odometer_at_purchase_km', $changes)
            ? $changes['odometer_at_purchase_km'] : $vehicle->odometer_at_purchase_km;
        $type = array_key_exists('fuel_type', $changes)
            ? $changes['fuel_type'] : $vehicle->fuel_type;
        $purchased = array_key_exists('purchased_on', $changes)
            ? $changes['purchased_on'] : $vehicle->purchased_on;

        if (in_array($type, ['eletrico', 'gnv'], true)) {
            throw ValidationException::withMessages([
                'fuel_type' => 'Há abastecimentos medidos em litros. Corrija o histórico antes de mudar para esta unidade.',
            ]);
        }
        foreach ($rows as $row) {
            if ($km !== null && (int) $row->odometer_km < $km) {
                throw ValidationException::withMessages([
                    'odometer_at_purchase_km' => 'Existem abastecimentos com quilometragem menor.',
                ]);
            }
            if ($purchased !== null && $row->effective_on < $purchased) {
                throw ValidationException::withMessages([
                    'purchased_on' => 'Existem abastecimentos anteriores a essa data de compra.',
                ]);
            }
        }
    }

    /** Stable fingerprint binds the UUID to actor, vehicle and FULL financial intent. */
    public function digest(int $case, int $actor, array $data, array $fuel): string
    {
        return hash('sha256', json_encode([
            'case' => $case,
            'actor' => $actor,
            'kind' => $data['kind'],
            'status' => $data['status'],
            'category_id' => $data['category_id'] ?? null,
            'category' => isset($data['category']) ? trim($data['category']) : null,
            'description' => trim($data['description']),
            'amount_cents' => (int) $data['amount_cents'],
            'effective_on' => $data['effective_on'],
            'paid_by_user_id' => $data['paid_by_user_id'],
            'fuel' => [
                'odometer_km' => (int) $fuel['odometer_km'],
                'volume_ml' => (int) $fuel['volume_ml'],
                'full_tank' => (bool) $fuel['full_tank'],
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Idempotent replay must never create another expense. */
    public function existing(string $key, int $case, int $actor, string $digest): ?int
    {
        $row = TenantDB::table('repasse_case_fuel_records')
            ->where('request_key', $key)->first();
        if (! $row) {
            return null;
        }
        if ((int) $row->repasse_case_id !== $case
            || (int) $row->recorded_by !== $actor
            || ! hash_equals($row->intent_sha256, $digest)) {
            throw new HttpException(409, 'Identificador de tentativa já utilizado com outros dados.');
        }

        return (int) $row->financial_entry_id;
    }

    public function record(
        int $case,
        int $entryId,
        Request $request,
        array $fuel,
        string $key,
        string $digest,
    ): void {
        TenantDB::table('repasse_case_fuel_records')->insert([
            'repasse_case_id' => $case,
            'financial_entry_id' => $entryId,
            'odometer_km' => $fuel['odometer_km'],
            'volume_ml' => $fuel['volume_ml'],
            'full_tank' => (bool) $fuel['full_tank'],
            'request_key' => $key,
            'intent_sha256' => $digest,
            'recorded_by' => $request->user('api')->getAuthIdentifier(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Millikm/L (integer): sum only completed full-to-full intervals.
     * Partial fill-ups between the two full tanks are included; first full
     * fill-up establishes the baseline and has no consumption estimate.
     */
    public function overview(int $case, object $vehicle, int $page = 1): array
    {
        $rows = $this->activeRows($case);
        $totalVolume = 0;
        $totalCost = 0;
        $distance = 0;
        $sampledMl = 0;
        $intervals = 0;
        $lastFullKm = null;
        $sinceLastFull = 0;
        $list = [];

        foreach ($rows as $row) {
            $km = (int) $row->odometer_km;
            $ml = (int) $row->volume_ml;
            $totalVolume += $ml;
            $totalCost += (int) $row->amount_cents;
            $intervalRate = null;
            $sinceLastFull += $ml;
            if ((bool) $row->full_tank) {
                if ($lastFullKm !== null && $km > $lastFullKm) {
                    $delta = $km - $lastFullKm;
                    $distance += $delta;
                    $sampledMl += $sinceLastFull;
                    $intervals++;
                    $intervalRate = intdiv($delta * 1000000 + intdiv($sinceLastFull, 2), $sinceLastFull);
                }
                $lastFullKm = $km;
                $sinceLastFull = 0;
            }
            $list[] = [
                'id' => (int) $row->id,
                'financial_entry_id' => (int) $row->financial_entry_id,
                'effective_on' => $row->effective_on,
                'odometer_km' => $km,
                'volume_ml' => $ml,
                'full_tank' => (bool) $row->full_tank,
                'amount_cents' => (int) $row->amount_cents,
                'description' => $row->description,
                'interval_km_per_l_x1000' => $intervalRate,
            ];
        }
        $total = count($list);
        $pages = max(1, intdiv($total + 19, 20));
        $page = min($page, $pages);
        // Display recent first, without losing the true chronological metrics.
        $visible = array_slice(array_reverse($list), ($page - 1) * 20, 20);

        return [
            'odometer_at_purchase_km' => $vehicle->odometer_at_purchase_km === null
                ? null : (int) $vehicle->odometer_at_purchase_km,
            'fuel_type' => $vehicle->fuel_type,
            'records_count' => $total,
            'total_volume_ml' => $totalVolume,
            'total_cost_cents' => $totalCost,
            'completed_intervals' => $intervals,
            'sampled_distance_km' => $distance,
            'sampled_volume_ml' => $sampledMl,
            'average_km_per_l_x1000' => $sampledMl > 0
                ? intdiv($distance * 1000000 + intdiv($sampledMl, 2), $sampledMl)
                : null,
            'records' => [
                'data' => $visible, 'current_page' => $page,
                'last_page' => $pages, 'total' => $total, 'per_page' => 20,
            ],
        ];
    }
}
