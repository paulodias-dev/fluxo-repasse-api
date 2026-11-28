<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\CaseOperations;
use App\Services\VehicleFinanceWorkspace;
use App\Services\VehicleFuelTracking;
use App\Support\TenantDB;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class VehicleFuelController extends Controller
{
    public function __construct(
        private readonly CaseOperations $operations,
        private readonly VehicleFuelTracking $tracking,
        private readonly VehicleFinanceWorkspace $workspace,
    ) {}

    public function index(Request $request, int $case): JsonResponse
    {
        $input = $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $vehicle = $this->operations->ensureExists($case);

        return response()->json([
            'data' => $this->tracking->overview($case, $vehicle, (int) ($input['page'] ?? 1)),
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * Correct operational readings without mutating/duplicating the expense.
     * Financial amount/date corrections continue to use finance/entries/replace.
     */
    public function update(Request $request, int $case, int $fuelRecord): JsonResponse
    {
        $this->operations->restrict($request, [
            'odometer_km', 'volume_ml', 'full_tank', 'reason',
        ]);
        $input = $request->validate([
            'odometer_km' => ['required', 'integer', 'min:0', 'max:9999999'],
            'volume_ml' => ['required', 'integer', 'min:1', 'max:2000000'],
            'full_tank' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $changed = DB::transaction(function () use ($request, $case, $fuelRecord, $input): bool {
            $vehicle = $this->operations->editable($case);
            $row = TenantDB::table('repasse_case_fuel_records')
                ->where('id', $fuelRecord)->where('repasse_case_id', $case)
                ->lockForUpdate()->firstOrFail();
            $finance = TenantDB::table('repasse_case_financial_entries')
                ->where('id', $row->financial_entry_id)->where('repasse_case_id', $case)
                ->lockForUpdate()->firstOrFail();
            if ($finance->voided_at !== null || $finance->status !== 'realized'
                || $finance->kind !== 'expense') {
                throw ValidationException::withMessages([
                    'fuel' => 'Abastecimento cancelado ou substituído não pode ser corrigido.',
                ]);
            }

            $this->tracking->validateReading(
                $case, $vehicle, $input, $finance->effective_on, (int) $row->id,
            );
            if ((int) $row->odometer_km === (int) $input['odometer_km']
                && (int) $row->volume_ml === (int) $input['volume_ml']
                && (bool) $row->full_tank === (bool) $input['full_tank']) {
                return false;
            }

            TenantDB::table('repasse_case_fuel_records')->where('id', $row->id)->update([
                'odometer_km' => $input['odometer_km'],
                'volume_ml' => $input['volume_ml'],
                'full_tank' => (bool) $input['full_tank'],
                'updated_at' => now(),
            ]);
            $this->workspace->event($case, (int) $row->financial_entry_id,
                $request, 'fuel_corrected', [
                    'previous' => [
                        'odometer_km' => (int) $row->odometer_km,
                        'volume_ml' => (int) $row->volume_ml,
                        'full_tank' => (bool) $row->full_tank,
                    ],
                    'current' => [
                        'odometer_km' => (int) $input['odometer_km'],
                        'volume_ml' => (int) $input['volume_ml'],
                        'full_tank' => (bool) $input['full_tank'],
                    ],
                    'reason' => trim($input['reason']),
                ]);
            $this->operations->event($case, $request, 'vehicle_fuel_corrected');

            return true;
        }, 3);

        return response()->json(['changed' => $changed])
            ->header('Cache-Control', 'no-store, private');
    }
}
