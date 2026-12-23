<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\TenantDB;
use App\Services\RepasseFinancialOverview;
use App\Services\VehicleLookupService;
use App\Services\VehicleFuelTracking;
use App\Services\VehicleCashLedger;
use App\Support\TenantContext;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class RepasseCaseController extends Controller
{
    private const OPERATIONAL_STATUSES = [
        'ready_for_sale',
        'awaiting_documents',
        'awaiting_paint',
        'awaiting_mechanics',
        'awaiting_tow',
        'sold',
        'completed',
    ];

    public function __construct(
        private readonly RepasseFinancialOverview $repasseOverview,
        private readonly VehicleLookupService $vehicleLookup,
        private readonly VehicleFuelTracking $fuelTracking,
        private readonly VehicleCashLedger $cashLedger
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', Rule::in(['all', 'draft', 'archived'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $query = TenantDB::table('repasse_cases')->select([
            'id',
            'title',
            'description',
            'status',
            'operational_status',
            'plate',
            'brand',
            'model',
            'purpose',
            'purchased_on',
            'purchase_amount_cents',
            'sale_amount_cents',
            'created_at',
            'updated_at',
        ]);
        $query->whereNull('admin_deleted_at');
        if (($filters['status'] ?? 'all') !== 'all') {
            $query->where('status', $filters['status']);
        }
        if (trim($filters['search'] ?? '') !== '') {
            $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($filters['search']));
            $query->where(function ($search) use ($term): void {
                $search->where('title', 'like', '%' . $term . '%')
                    ->orWhere('plate', 'like', '%' . $term . '%')
                    ->orWhere('chassis', 'like', '%' . $term . '%')
                    ->orWhere('brand', 'like', '%' . $term . '%')
                    ->orWhere('model', 'like', '%' . $term . '%')
                    ->orWhere('purchase_location', 'like', '%' . $term . '%');
            });
        }
        return response()->json($query->orderByDesc('id')->paginate(15))
            ->header('Cache-Control', 'no-store');
    }

    public function show(int $case): JsonResponse
    {
        return response()->json(['data' => $this->details($case)])->header('Cache-Control', 'no-store');
    }

    /**
     * Revisão pontual, somente leitura, antes do arquivamento operacional.
     * Não é quitação, pagamento, baixa contábil nem regra que obriga venda.
     * Consulta todos os registros, sem usar páginas limitadas a 15 itens.
     */
    private function closeoutSnapshot(int $case): array
    {
        $vehicle = TenantDB::table('repasse_cases')->where('id', $case)->whereNull('admin_deleted_at')->first([
            'id',
            'title',
            'status',
            'updated_at',
            'purchase_amount_cents',
            'sale_amount_cents',
            'sold_on',
        ]);
        if (!$vehicle) {
            abort(404);
        }

        $openTasks = TenantDB::table('repasse_case_tasks')
            ->where('repasse_case_id', $case)
            ->whereIn('status', ['pending', 'doing'])->count();
        $pendingChecklist = TenantDB::table('repasse_case_checklist')
            ->where('repasse_case_id', $case)->whereNull('checked_at')->count();
        $documents = TenantDB::table('repasse_case_evidence')
            ->where('repasse_case_id', $case)->whereNull('archived_at')->count();

        $money = TenantDB::table('repasse_case_financial_entries')
            ->where('repasse_case_id', $case)->whereNull('voided_at')
            ->selectRaw("
                COALESCE(SUM(CASE WHEN kind = 'expense' AND status = 'realized'
                    THEN amount_cents ELSE 0 END), 0) AS realized_expenses,
                COALESCE(SUM(CASE WHEN kind = 'income' AND status = 'realized'
                    THEN amount_cents ELSE 0 END), 0) AS realized_income,
                COALESCE(SUM(CASE WHEN kind = 'expense' AND status = 'planned'
                    THEN amount_cents ELSE 0 END), 0) AS planned_expenses,
                COALESCE(SUM(CASE WHEN kind = 'income' AND status = 'planned'
                    THEN amount_cents ELSE 0 END), 0) AS planned_income,
                COALESCE(SUM(CASE WHEN kind = 'expense' AND status = 'planned'
                    THEN 1 ELSE 0 END), 0) AS planned_expense_count,
                COALESCE(SUM(CASE WHEN kind = 'income' AND status = 'planned'
                    THEN 1 ELSE 0 END), 0) AS planned_income_count
            ")->first();

        $purchase = $vehicle->purchase_amount_cents === null
            ? null : (int) $vehicle->purchase_amount_cents;
        $sale = $vehicle->sale_amount_cents === null
            ? null : (int) $vehicle->sale_amount_cents;
        $purchasePaid = (int) \App\Services\VehicleCashLedger::movements($case, 'purchase')->whereNull('reversed_at')->sum('amount_cents');
        $saleReceived = (int) \App\Services\VehicleCashLedger::movements($case, 'sale')->whereNull('reversed_at')->sum('amount_cents');
        $realizedExpenses = (int) $money->realized_expenses;
        $realizedIncome = (int) $money->realized_income;
        // Fluxos externos são declarativos e não alteram a margem gerencial.
        $repasses = $this->repasseOverview->forVehicle($case);
        $currentCost = $purchase === null ? null : $purchase + $realizedExpenses;
        $saleResult = $vehicle->sold_on === null || $sale === null || $currentCost === null
            ? null : $sale + $realizedIncome - $currentCost;

        // Cursores append-only evitam aceitar um snapshot antigo quando
        // duas operações diferentes conservam os mesmos totais e contagens.
        $caseEventCursor = (int) TenantDB::table('repasse_case_events')
            ->where('repasse_case_id', $case)->max('id');
        $repasseEventCursor = (int) TenantDB::table('repasse_settlement_events as e')
            ->join('repasse_settlements as s', 's.id', '=', 'e.settlement_id')
            ->where('s.repasse_case_id', $case)->max('e.id');

        return [
            'id' => (int) $vehicle->id,
            'title' => $vehicle->title,
            'status' => $vehicle->status,
            'updated_at' => $vehicle->updated_at,
            'purchase_amount_cents' => $purchase,
            'sale_amount_cents' => $sale,
            'sold_on' => $vehicle->sold_on,
            'current_cost_cents' => $currentCost,
            'sale_result_cents' => $saleResult,
            'purchase_paid_cents' => $purchasePaid,
            'purchase_remaining_cents' => $purchase === null ? null : max(0, $purchase - $purchasePaid),
            'sale_received_cents' => $saleReceived,
            'sale_remaining_cents' => $vehicle->sold_on === null || $sale === null ? null : max(0, $sale - $saleReceived),
            'expense_realized_cents' => $realizedExpenses,
            'income_realized_cents' => $realizedIncome,
            'expense_planned_cents' => (int) $money->planned_expenses,
            'income_planned_cents' => (int) $money->planned_income,
            'expense_planned_count' => (int) $money->planned_expense_count,
            'income_planned_count' => (int) $money->planned_income_count,
            'open_tasks_count' => $openTasks,
            'pending_checklist_count' => $pendingChecklist,
            'documents_count' => $documents,
            'case_event_cursor' => $caseEventCursor,
            'repasse_event_cursor' => $repasseEventCursor,
            // Pendências para ciência, NÃO quitação ou impeditivo absoluto de arquivo.
            'repasse_draft_count' => $repasses['controlled']['draft_count'],
            'repasse_approved_count' => $repasses['controlled']['approved_count'],
            'repasse_approved_cents' => $repasses['controlled']['approved_cents'],
            'repasse_paid_cents' => $repasses['controlled']['paid_cents'],
            'repasse_remaining_cents' => $repasses['controlled']['remaining_cents'],
            'repasse_external_direct_cents' => $repasses['external_reports']['direct_cents'],
            'repasse_external_proposal_cents' => $repasses['external_reports']['proposal_cents'],
            'repasse_overlap_needs_review' => $repasses['flags']['possible_overlap'],
            'repasse_overpaid_inconsistency' => $repasses['flags']['overpaid_inconsistency'],
        ];
    }


    private function closeoutHash(array $review): string
    {
        // Digest de leitura para concorrência; não equivale a assinatura jurídica.
        return hash('sha256', json_encode($review, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function closeoutReview(int $case): JsonResponse
    {
        $review = $this->closeoutSnapshot($case);
        $review['review_sha256'] = $this->closeoutHash($review);

        return response()->json([
            'data' => $review,
            'as_of' => now()->toIso8601String(),
        ])->header('Cache-Control', 'no-store, private');
    }

    private function hasOpenCloseoutItems(array $review): bool
    {
        return (int) $review['open_tasks_count']
            + (int) $review['pending_checklist_count']
            + (int) $review['expense_planned_count']
            + (int) $review['income_planned_count']
            + (int) $review['repasse_draft_count']
            + ($review['repasse_remaining_cents'] > 0 ? 1 : 0)
            + ($review['repasse_overlap_needs_review'] ? 1 : 0)
            + ($review['repasse_overpaid_inconsistency'] ? 1 : 0) > 0;
    }

    /**
     * Deve ser invocado DENTRO de transação para impedir o TOCTOU entre
     * conferir pendências e gravar o estado do veículo.
     * CaseOperations::editable() dos demais módulos bloqueia a mesma linha.
     */
    private function verifyCloseout(int $case, string $expectedSha, bool $acknowledge): array
    {
        $vehicle = TenantDB::table('repasse_cases')->where('id', $case)
            ->lockForUpdate()->first();
        if (!$vehicle) {
            abort(404);
        }
        \App\Services\VehicleSociety::assertMutable((int) $vehicle->tenant_id, $case);
        if ($vehicle->status !== 'draft') {
            throw ValidationException::withMessages([
                'status' => 'Veículo já concluído. Reabra para editar.',
            ]);
        }

        $review = $this->closeoutSnapshot($case);
        if (!hash_equals($this->closeoutHash($review), $expectedSha)) {
            abort(409, 'Os custos ou pendências mudaram. Confira novamente antes de concluir.');
        }
        if ($this->hasOpenCloseoutItems($review) && !$acknowledge) {
            throw ValidationException::withMessages([
                'acknowledge_pending' => 'Confirme a ciência das pendências antes de concluir.',
            ]);
        }

        return $review;
    }

    /**
     * Macro 47 — concluir a ficha (com ou sem venda) numa transação.
     * Continua possível encerrar veículo sem venda registrada.
     */
    public function completeVehicle(Request $request, int $case): JsonResponse
    {
        $this->rejectUnknown($request, [
            'expected_closeout_sha256',
            'acknowledge_pending',
        ]);
        $data = $request->validate([
            'expected_closeout_sha256' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'acknowledge_pending' => ['required', 'boolean'],
        ]);
        $pending = DB::transaction(function () use ($request, $case, $data): bool {
            \App\Services\WorkspacePilot::guardSecondaryWrite($request->user('api'));
            $review = $this->verifyCloseout(
                $case,
                $data['expected_closeout_sha256'],
                $data['acknowledge_pending']
            );
            TenantDB::table('repasse_cases')->where('id', $case)->update([
                'status' => 'archived',
                'operational_status' => $review['sold_on'] === null ? 'completed' : 'sold',
                'updated_by' => $request->user('api')->id,
                'updated_at' => now(),
            ]);
            $this->record($case, $request, 'case_archived');

            return $this->hasOpenCloseoutItems($review);
        }, 3);

        return response()->json([
            'data' => $this->details($case),
            'pending_acknowledged' => $pending,
            'financial_authorization' => false,
            'payment_executed' => false,
            'obligation_created' => false,
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * Macro 47 — registrar/revisar venda e concluir o acompanhamento
     * atomicamente. NUNCA lança receita extra, dívida, quitação ou repasse.
     */
    public function completeSale(Request $request, int $case): JsonResponse
    {
        $this->rejectUnknown($request, [
            'sale_amount_cents',
            'sold_on',
            'buyer_name',
            'buyer_cpf',
            'buyer_phone',
            'expected_closeout_sha256',
            'acknowledge_pending',
            'odometer_at_sale_km',
        ]);
        $request->merge([
            'buyer_cpf' => $request->filled('buyer_cpf')
                ? preg_replace('/\D+/', '', (string) $request->input('buyer_cpf')) : null,
            'buyer_phone' => $request->filled('buyer_phone')
                ? preg_replace('/\D+/', '', (string) $request->input('buyer_phone')) : null,
        ]);
        $data = $request->validate([
            'sale_amount_cents' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'sold_on' => ['required', 'date_format:Y-m-d'],
            'buyer_name' => ['sometimes', 'nullable', 'string', 'max:180'],
            'buyer_cpf' => ['sometimes', 'nullable', 'regex:/^\d{11}$/'],
            'buyer_phone' => ['sometimes', 'nullable', 'regex:/^\d{10,11}$/'],
            'odometer_at_sale_km' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:9999999'],
            'expected_closeout_sha256' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'acknowledge_pending' => ['required', 'boolean'],
        ]);

        $result = DB::transaction(function () use ($request, $case, $data): array {
            \App\Services\WorkspacePilot::guardSecondaryWrite($request->user('api'));
            $review = $this->verifyCloseout(
                $case,
                $data['expected_closeout_sha256'],
                $data['acknowledge_pending']
            );

            $commercial = TenantDB::table('repasse_cases')->where('id', $case)
                ->first(['purchased_on', 'odometer_at_purchase_km']);
            $purchasedOn = $commercial?->purchased_on;
            $this->assertSaleCoherence(
                $data['sold_on'],
                $purchasedOn,
                $data['sale_amount_cents']
            );
            if (
                ($data['odometer_at_sale_km'] ?? null) !== null
                && $commercial?->odometer_at_purchase_km !== null
                && (int) $data['odometer_at_sale_km'] < (int) $commercial->odometer_at_purchase_km
            ) {
                throw ValidationException::withMessages([
                    'odometer_at_sale_km' => 'A quilometragem da venda não pode ser menor que a da compra.',
                ]);
            }
            // Uma obrigação aprovada congela os valores comerciais de origem.
            $saleChanged = $review['sold_on'] !== $data['sold_on']
                || $review['sale_amount_cents'] !== (int) $data['sale_amount_cents'];
            if ($saleChanged) {
                \App\Services\VehicleCashLedger::assertProfileChange($case, ['sold_on', 'sale_amount_cents']);
                $this->assertNoApprovedSettlement($case);
            }

            $buyer = trim((string) ($data['buyer_name'] ?? ''));
            $updates = [
                'sale_amount_cents' => (int) $data['sale_amount_cents'],
                'sold_on' => $data['sold_on'],
                'buyer_name' => $buyer !== '' ? $buyer : null,
                'buyer_cpf' => $data['buyer_cpf'] ?? null,
                'buyer_phone' => $data['buyer_phone'] ?? null,
                'status' => 'archived',
                'operational_status' => 'sold',
                'updated_by' => $request->user('api')->id,
                'updated_at' => now(),
            ];
            if (array_key_exists('odometer_at_sale_km', $data)) {
                $updates['odometer_at_sale_km'] = $data['odometer_at_sale_km'];
            }
            TenantDB::table('repasse_cases')->where('id', $case)->update($updates);
            $profile = TenantDB::table('repasse_cases')->where('id', $case)->first([
                'id', 'purchase_amount_cents', 'purchased_on', 'sale_amount_cents', 'sold_on',
            ]);
            $this->cashLedger->settleDeclaredProfile(
                $case,
                $profile,
                (int) $request->user('api')->id,
                null,
                true,
            );

            // Um só evento auditável para uma única ação de usuário.
            $this->record($case, $request, 'case_sale_completed');

            return [
                'review' => $review,
                'pending_acknowledged' => $this->hasOpenCloseoutItems($review),
            ];
        }, 3);

        return response()->json([
            'data' => $this->details($case),
            'pending_acknowledged' => $result['pending_acknowledged'],
            'financial_authorization' => false,
            'payment_executed' => false,
            'obligation_created' => false,
        ])->header('Cache-Control', 'no-store, private');
    }


    public function store(Request $request): JsonResponse
    {
        $this->rejectUnknown($request, [
            'title',
            'description',
            'plate',
            'chassis',
            'brand',
            'model',
            'model_year',
            'vehicle_type',
            'vehicle_version',
            'purchase_location',
            'purpose',
            'seller_name',
            'buyer_name',
            'purchased_on',
            'delivered_on',
            'sold_on',
            'purchase_amount_cents',
            'sale_amount_cents',
            'request_key',
            'fipe_quote_token',
            'odometer_at_purchase_km',
            'fuel_type',
            'operational_status'
        ]);
        $data = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:180'],
            'description' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'plate' => ['sometimes', 'nullable', 'string', 'max:10'],
            'purpose' => ['sometimes', 'required', 'string', Rule::in(['personal', 'commercial'])],
            'chassis' => ['sometimes', 'nullable', 'string', 'max:30'],
            'brand' => ['sometimes', 'nullable', 'string', 'max:100'],
            'model' => ['sometimes', 'nullable', 'string', 'max:120'],
            'model_year' => ['sometimes', 'nullable', 'integer', 'min:1900', 'max:2100'],
            'vehicle_type' => ['sometimes', 'nullable', Rule::in(['cars', 'motorcycles', 'trucks'])],
            'vehicle_version' => ['sometimes', 'nullable', 'string', 'max:180'],
            'odometer_at_purchase_km' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:9999999'],
            'fuel_type' => [
                'sometimes',
                'nullable',
                Rule::in([
                    'gasolina',
                    'etanol',
                    'flex',
                    'diesel',
                    'gnv',
                    'hibrido',
                    'eletrico',
                    'outro',
                ])
            ],
            'purchase_location' => ['sometimes', 'nullable', 'string', 'max:180'],
            'seller_name' => ['sometimes', 'nullable', 'string', 'max:180'],
            'buyer_name' => ['sometimes', 'nullable', 'string', 'max:180'],
            'purchased_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'delivered_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'sold_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'purchase_amount_cents' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999999999999'],
            'sale_amount_cents' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999999999999'],
            'operational_status' => ['sometimes', Rule::in(self::OPERATIONAL_STATUSES)],
            'request_key' => ['sometimes', 'uuid'],
            'fipe_quote_token' => ['sometimes', 'string', 'size:48', 'regex:/^[A-Za-z0-9]+$/'],
        ]);
        $data['title'] = trim($data['title']);
        if (mb_strlen($data['title']) < 2) {
            throw ValidationException::withMessages(['title' => 'Identificação inválida.']);
        }
        $data['plate'] = $this->validatedPlate($data['plate'] ?? null);
        $this->assertSaleCoherence(
            $data['sold_on'] ?? null,
            $data['purchased_on'] ?? null,
            $data['sale_amount_cents'] ?? null
        );

        $requestKey = $data['request_key'] ?? null;
        $quoteToken = $data['fipe_quote_token'] ?? null;
        unset($data['request_key'], $data['fipe_quote_token']);
        ksort($data);
        $payloadHash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
            . '|' . (string) $quoteToken);

        $created = DB::transaction(function () use ($request, $data, $requestKey, $payloadHash, $quoteToken): array {
            \App\Services\WorkspacePilot::guardSecondaryWrite($request->user('api'));
            $tenant = TenantContext::requireId();
            // Serializa criações/edições de placa por empresa; evita race de duplicidade.
            DB::table('tenants')->where('id', $tenant)->lockForUpdate()->first();
            if ($requestKey !== null) {
                $existing = TenantDB::table('vehicle_create_requests')
                    ->where('request_key', $requestKey)->first();
                if ($existing) {
                    if (!hash_equals($existing->payload_sha256, $payloadHash)) {
                        abort(409, 'Esta tentativa de cadastro já foi usada com outros dados.');
                    }
                    return ['id' => (int) $existing->repasse_case_id, 'new' => false];
                }
            }
            // Keep exact retries of legacy creates valid; reject every new record without a definitive plate.
            if ($data['plate'] === null) {
                throw ValidationException::withMessages(['plate' => 'Informe a placa definitiva do veículo.']);
            }
            if (empty($data['sold_on'])) {
                $this->assertNoDuplicateActivePlate($data['plate']);
            }
            $fipe = [];
            if ($quoteToken !== null) {
                $quote = $this->vehicleLookup->claimQuote(
                    $quoteToken,
                    (int) $request->user('api')->id,
                    $data
                );
                if (!$quote) {
                    throw ValidationException::withMessages([
                        'fipe_quote_token' => 'Referência FIPE expirada ou incompatível. Consulte novamente ou salve sem FIPE.',
                    ]);
                }
                $fipe = [
                    'fipe_code' => $quote['fipe_code'],
                    'fipe_reference_month' => $quote['fipe_reference_month'],
                    'fipe_price_cents' => $quote['fipe_price_cents'],
                    'fipe_source' => $quote['fipe_source'],
                    'fipe_queried_at' => now(),
                ];
            }
            if (empty($data['sold_on'])) {
                \App\Services\CompanyPlan::check();
            }
            $id = TenantDB::table('repasse_cases')->insertGetId([
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'status' => 'draft',
                'operational_status' => $data['operational_status'] ?? 'ready_for_sale',
                'created_by' => $request->user('api')->id,
                'updated_by' => $request->user('api')->id,
                'created_at' => now(),
                'updated_at' => now(),
            ] + array_intersect_key($data, array_flip([
                    'plate',
                    'chassis',
                    'brand',
                    'model',
                    'model_year',
                    'purpose',
                    'vehicle_type',
                    'vehicle_version',
                    'purchase_location',
                    'seller_name',
                    'buyer_name',
                    'purchased_on',
                    'delivered_on',
                    'sold_on',
                    'purchase_amount_cents',
                    'sale_amount_cents',
                    'odometer_at_purchase_km',
                    'fuel_type',
                ])) + $fipe);
            if ($requestKey !== null)
                TenantDB::table('vehicle_create_requests')->insert([
                    'request_key' => $requestKey,
                    'payload_sha256' => $payloadHash,
                    'repasse_case_id' => $id,
                    'created_by' => $request->user('api')->id,
                    'created_at' => now(),
                ]);
            $profile = TenantDB::table('repasse_cases')->where('id', $id)->first([
                'id', 'purchase_amount_cents', 'purchased_on', 'sale_amount_cents', 'sold_on',
            ]);
            $this->cashLedger->settleDeclaredProfile(
                $id,
                $profile,
                (int) $request->user('api')->id,
            );
            $this->record($id, $request, 'case_created');
            \App\Services\ActivationMilestones::record($tenant, 'vehicle_created');
            return ['id' => $id, 'new' => true];
        }, 3);

        return response()->json([
            'data' => $this->details($created['id']),
            'created' => $created['new']
        ], $created['new'] ? 201 : 200)
            ->header('Cache-Control', 'no-store, private');
    }

    private function validatedPlate(?string $plate): ?string
    {
        if ($plate === null || trim($plate) === '')
            return null;
        $normalized = VehicleLookupService::normalizePlate($plate);
        if ($normalized === null) {
            throw ValidationException::withMessages([
                'plate' => 'Placa inválida. Informe AAA1234 ou AAA1A23.',
            ]);
        }
        return $normalized;
    }

    private function assertNoDuplicateActivePlate(string $plate, ?int $exceptId = null): void
    {
        $query = TenantDB::table('repasse_cases')
            ->where('plate', $plate)->where('status', 'draft')
            ->whereNull('sold_on')->whereNull('admin_deleted_at');
        if ($exceptId !== null)
            $query->where('id', '!=', $exceptId);
        if ($query->exists()) {
            throw ValidationException::withMessages([
                'plate' => 'Já existe um veículo ativo com esta placa na sua empresa.',
            ]);
        }
    }

    public function update(Request $request, int $case): JsonResponse
    {
        $this->rejectUnknown($request, ['title', 'description', 'status', 'operational_status', 'plate', 'chassis', 'brand', 'model', 'model_year', 'vehicle_type', 'vehicle_version', 'purchase_location', 'seller_name', 'buyer_name', 'purchased_on', 'delivered_on', 'sold_on', 'purchase_amount_cents', 'sale_amount_cents', 'odometer_at_purchase_km', 'fuel_type', 'purpose', 'request_key', 'expected_updated_at']);
        $data = $request->validate([
            'request_key' => ['sometimes', 'uuid'],
            'expected_updated_at' => ['sometimes', 'nullable', 'date'],
            'title' => ['sometimes', 'required', 'string', 'min:2', 'max:180'],
            'description' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'status' => ['sometimes', Rule::in(['draft', 'archived'])],
            'operational_status' => ['sometimes', Rule::in(self::OPERATIONAL_STATUSES)],
            'plate' => ['sometimes', 'nullable', 'string', 'max:10'],
            'purpose' => ['sometimes', 'required', 'string', Rule::in(['personal', 'commercial'])],
            'chassis' => ['sometimes', 'nullable', 'string', 'max:30'],
            'brand' => ['sometimes', 'nullable', 'string', 'max:100'],
            'model' => ['sometimes', 'nullable', 'string', 'max:120'],
            'model_year' => ['sometimes', 'nullable', 'integer', 'min:1900', 'max:2100'],
            'vehicle_type' => ['sometimes', 'nullable', Rule::in(['cars', 'motorcycles', 'trucks'])],
            'vehicle_version' => ['sometimes', 'nullable', 'string', 'max:180'],
            'odometer_at_purchase_km' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:9999999'],
            'fuel_type' => [
                'sometimes',
                'nullable',
                Rule::in([
                    'gasolina',
                    'etanol',
                    'flex',
                    'diesel',
                    'gnv',
                    'hibrido',
                    'eletrico',
                    'outro',
                ])
            ],
            'purchase_location' => ['sometimes', 'nullable', 'string', 'max:180'],
            'seller_name' => ['sometimes', 'nullable', 'string', 'max:180'],
            'buyer_name' => ['sometimes', 'nullable', 'string', 'max:180'],
            'purchased_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'delivered_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'sold_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'purchase_amount_cents' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999999999999'],
            'sale_amount_cents' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999999999999'],
        ]);
        $requestKey = $data['request_key'] ?? null;
        $expectedUpdatedAt = $data['expected_updated_at'] ?? null;
        unset($data['request_key'], $data['expected_updated_at']);
        if ($data === []) {
            throw ValidationException::withMessages(['title' => 'Informe uma alteração.']);
        }
        if (array_key_exists('plate', $data)) {
            $data['plate'] = $this->validatedPlate($data['plate']);
        }
        ksort($data);
        $intentHash = hash('sha256', json_encode([
            'case' => $case,
            'payload' => $data,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $changed = DB::transaction(function () use ($request, $case, $data, $requestKey, $expectedUpdatedAt, $intentHash): bool {
            \App\Services\WorkspacePilot::guardSecondaryWrite($request->user('api'));
            $tenantId = TenantContext::requireId();
            DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->first();
            if ($requestKey !== null) {
                $existingRequest = TenantDB::table('vehicle_update_requests')
                    ->where('request_key', $requestKey)->lockForUpdate()->first();
                if ($existingRequest) {
                    abort_unless(
                        hash_equals($existingRequest->intent_sha256, $intentHash),
                        409,
                        'Esta tentativa de edição já foi usada com outros dados.'
                    );
                    return false;
                }
            }
            $current = TenantDB::table('repasse_cases')->where('id', $case)->whereNull('admin_deleted_at')->lockForUpdate()->first();
            if (!$current)
                abort(404);
            if ($expectedUpdatedAt !== null) {
                $expected = \Illuminate\Support\Carbon::parse($expectedUpdatedAt);
                $actual = \Illuminate\Support\Carbon::parse((string) $current->updated_at);
                abort_unless(
                    $expected->equalTo($actual),
                    409,
                    'O veículo foi alterado por outra operação. Atualize a ficha antes de salvar novamente.'
                );
            }
            $title = array_key_exists('title', $data) ? trim($data['title']) : $current->title;
            if (mb_strlen($title) < 2) {
                throw ValidationException::withMessages(['title' => 'Título inválido.']);
            }
            $newPlate = array_key_exists('plate', $data) ? $data['plate'] : $current->plate;
            $newStatus = $data['status'] ?? $current->status;
            $currentOperationalStatus = $current->operational_status ?? 'ready_for_sale';
            $newOperationalStatus = $data['operational_status'] ?? $currentOperationalStatus;
            if (
                $current->status === 'archived' && $newStatus === 'draft' &&
                DB::table('vehicle_ownership_transfers')
                    ->where('source_vehicle_id', $case)->exists()
            ) {
                throw ValidationException::withMessages([
                    'status' =>
                        'Veículo transferido: a ficha original é arquivo permanente e não pode ser reaberta.'
                ]);
            }
            $sold = array_key_exists('sold_on', $data) ? $data['sold_on'] : $current->sold_on;
            if ($newStatus === 'draft' && !$sold && ($current->status !== 'draft' || $current->sold_on)) {
                \App\Services\CompanyPlan::check();
            }
            if (trim((string) $current->plate) !== '' && $newPlate === null) {
                throw ValidationException::withMessages(['plate' => 'Não é permitido remover uma placa já cadastrada.']);
            }
            if ($newStatus === 'draft' && !$sold && $newPlate === null && ($current->status !== 'draft' || $current->sold_on)) {
                throw ValidationException::withMessages(['plate' => 'Informe a placa antes de reativar o veículo.']);
            }
            if ($newPlate && $newStatus === 'draft' && !$sold)
                $this->assertNoDuplicateActivePlate($newPlate, $case);
            $description = array_key_exists('description', $data) ? $data['description'] : $current->description;
            $status = $data['status'] ?? $current->status;
            if ($status === 'archived' && $current->status !== 'archived') {
                throw ValidationException::withMessages([
                    'status' => 'Para concluir, utilize a conferência de pendências e a ação Concluir veículo.',
                ]);
            }

            if (array_intersect(array_keys($data), ['sold_on', 'purchased_on', 'sale_amount_cents']) !== []) {
                $value = static fn(string $field) => array_key_exists($field, $data)
                    ? $data[$field] : $current->{$field};
                $this->assertSaleCoherence(
                    $value('sold_on'),
                    $value('purchased_on'),
                    $value('sale_amount_cents')
                );
            }
            $profileUpdates = [];
            foreach ([
                'plate',
                'chassis',
                'brand',
                'model',
                'model_year',
                'vehicle_type',
                'vehicle_version',
                'purchase_location',
                'seller_name',
                'buyer_name',
                'purchased_on',
                'delivered_on',
                'sold_on',
                'purchase_amount_cents',
                'sale_amount_cents',
                'odometer_at_purchase_km',
                'fuel_type',
                'purpose'
            ] as $field) {
                if (
                    array_key_exists($field, $data) &&
                    (string) ($data[$field] ?? '') !== (string) ($current->{$field} ?? '')
                ) {
                    $profileUpdates[$field] = $data[$field];
                }
            }
            \App\Services\VehicleSociety::assertMutable((int) $current->tenant_id, $case);
            \App\Services\VehicleCashLedger::assertProfileChange($case, array_keys($profileUpdates));
            // Do not allow edits that contradict existing active full/partial fill-ups.
            $this->fuelTracking->validateVehicleProfileChange($case, $current, $profileUpdates);
            if (
                array_intersect(
                    array_keys($profileUpdates),
                    ['purchase_amount_cents', 'purchased_on', 'sale_amount_cents', 'sold_on']
                ) !== []
            ) {
                $this->assertNoApprovedSettlement($case);
            }
            // Identificação alterada? Não manter referência FIPE da versão anterior.
            if (
                array_intersect(
                    array_keys($profileUpdates),
                    ['plate', 'brand', 'model', 'model_year', 'vehicle_type', 'vehicle_version']
                ) !== []
            ) {
                $profileUpdates += [
                    'fipe_code' => null,
                    'fipe_reference_month' => null,
                    'fipe_price_cents' => null,
                    'fipe_source' => null,
                    'fipe_queried_at' => null,
                ];
            }
            if (
                $current->status === 'archived' && $status === 'archived' &&
                ($title !== $current->title || $description !== $current->description || $profileUpdates !== []
                    || $newOperationalStatus !== $currentOperationalStatus)
            ) {
                throw ValidationException::withMessages(['status' => 'Reabra o dossiê para editar.']);
            }
            $operationalStatusChanged = $newOperationalStatus !== $currentOperationalStatus;
            if (
                $title === $current->title && $description === $current->description
                && $status === $current->status && $profileUpdates === []
                && !$operationalStatusChanged
            ) {
                if ($requestKey !== null) {
                    TenantDB::table('vehicle_update_requests')->insert([
                        'tenant_id' => $tenantId,
                        'request_key' => $requestKey,
                        'intent_sha256' => $intentHash,
                        'repasse_case_id' => $case,
                        'created_by' => $request->user('api')->id,
                        'created_at' => now(),
                    ]);
                }
                return false;
            }
            TenantDB::table('repasse_cases')->where('id', $case)->update([
                'title' => $title,
                'description' => $description,
                'status' => $status,
                'operational_status' => $newOperationalStatus,
                'updated_by' => $request->user('api')->id,
                'updated_at' => now(),
            ] + $profileUpdates);
            $profile = TenantDB::table('repasse_cases')->where('id', $case)->first([
                'id', 'purchase_amount_cents', 'purchased_on', 'sale_amount_cents', 'sold_on',
            ]);
            $this->cashLedger->settleDeclaredProfile(
                $case,
                $profile,
                (int) $request->user('api')->id,
                null,
                array_intersect(
                    array_keys($profileUpdates),
                    ['purchase_amount_cents', 'purchased_on', 'sale_amount_cents', 'sold_on']
                ) !== [],
            );
            $event = $status !== $current->status
                ? ($status === 'archived' ? 'case_archived' : 'case_reopened')
                : ($operationalStatusChanged ? 'vehicle_operational_status_changed' : 'case_updated');
            $this->record($case, $request, $event);
            if ($requestKey !== null) {
                TenantDB::table('vehicle_update_requests')->insert([
                    'tenant_id' => $tenantId,
                    'request_key' => $requestKey,
                    'intent_sha256' => $intentHash,
                    'repasse_case_id' => $case,
                    'created_by' => $request->user('api')->id,
                    'created_at' => now(),
                ]);
            }
            return true;
        });
        return response()->json(['data' => $this->details($case), 'changed' => $changed])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Edita exclusivamente o perfil comercial da compra.
     *
     * A ficha cadastral não deve alterar valores financeiros por acidente.
     * Baixas ativas precisam ser estornadas explicitamente antes da alteração;
     * depois do salvamento, a baixa declarativa integral é recriada de forma
     * idempotente quando valor e data continuam informados.
     */
    public function updatePurchaseProfile(Request $request, int $case): JsonResponse
    {
        $this->rejectUnknown($request, [
            'purchase_amount_cents',
            'purchased_on',
            'odometer_at_purchase_km',
            'reason',
            'request_key',
            'expected_updated_at',
        ]);
        $data = $request->validate([
            'purchase_amount_cents' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999999999999'],
            'purchased_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'odometer_at_purchase_km' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:9999999'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'request_key' => ['required', 'uuid'],
            'expected_updated_at' => ['sometimes', 'nullable', 'date'],
        ]);
        $reason = trim((string) $data['reason']);
        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['reason' => 'Justifique a alteração da compra.']);
        }

        $requestKey = (string) $data['request_key'];
        $expectedUpdatedAt = $data['expected_updated_at'] ?? null;
        unset($data['reason'], $data['request_key'], $data['expected_updated_at']);
        ksort($data);
        $intentHash = hash('sha256', json_encode([
            'case' => $case,
            'profile' => $data,
            'reason' => $reason,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        $changed = DB::transaction(function () use (
            $request,
            $case,
            $data,
            $requestKey,
            $expectedUpdatedAt,
            $intentHash,
            $reason,
        ): bool {
            \App\Services\WorkspacePilot::guardSecondaryWrite($request->user('api'));
            $tenantId = TenantContext::requireId();
            DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->first();

            $existingRequest = TenantDB::table('vehicle_update_requests')
                ->where('request_key', $requestKey)->lockForUpdate()->first();
            if ($existingRequest) {
                abort_unless(
                    hash_equals($existingRequest->intent_sha256, $intentHash),
                    409,
                    'Esta tentativa de edição já foi usada com outros dados.'
                );
                return false;
            }

            $current = TenantDB::table('repasse_cases')
                ->where('id', $case)->whereNull('admin_deleted_at')
                ->lockForUpdate()->first();
            if (!$current) {
                abort(404);
            }
            if ($current->status !== 'draft') {
                throw ValidationException::withMessages([
                    'status' => 'Reabra o veículo antes de editar os dados da compra.',
                ]);
            }
            if ($expectedUpdatedAt !== null) {
                $expected = \Illuminate\Support\Carbon::parse($expectedUpdatedAt);
                $actual = \Illuminate\Support\Carbon::parse((string) $current->updated_at);
                abort_unless(
                    $expected->equalTo($actual),
                    409,
                    'O veículo foi alterado por outra operação. Atualize a ficha antes de salvar novamente.'
                );
            }

            $profileUpdates = [];
            foreach (['purchase_amount_cents', 'purchased_on', 'odometer_at_purchase_km'] as $field) {
                if (
                    array_key_exists($field, $data) &&
                    (string) ($data[$field] ?? '') !== (string) ($current->{$field} ?? '')
                ) {
                    $profileUpdates[$field] = $data[$field];
                }
            }

            $nextPurchaseAmount = array_key_exists('purchase_amount_cents', $data)
                ? $data['purchase_amount_cents']
                : $current->purchase_amount_cents;
            $nextPurchasedOn = array_key_exists('purchased_on', $data)
                ? $data['purchased_on']
                : $current->purchased_on;
            if (($nextPurchaseAmount === null) !== ($nextPurchasedOn === null)) {
                throw ValidationException::withMessages([
                    'purchase_amount_cents' => 'Valor e data da compra devem ser informados juntos.',
                ]);
            }

            \App\Services\VehicleSociety::assertMutable((int) $current->tenant_id, $case);
            if (array_intersect(array_keys($profileUpdates), ['purchase_amount_cents', 'purchased_on']) !== []) {
                \App\Services\VehicleCashLedger::assertProfileChange(
                    $case,
                    ['purchase_amount_cents', 'purchased_on'],
                );
                $this->assertNoApprovedSettlement($case);
            }
            $this->fuelTracking->validateVehicleProfileChange($case, $current, $profileUpdates);

            if ($profileUpdates !== []) {
                TenantDB::table('repasse_cases')->where('id', $case)->update([
                    ...$profileUpdates,
                    'updated_by' => $request->user('api')->id,
                    'updated_at' => now(),
                ]);
                $profile = TenantDB::table('repasse_cases')->where('id', $case)->first([
                    'id', 'purchase_amount_cents', 'purchased_on', 'sale_amount_cents', 'sold_on',
                ]);
                $this->cashLedger->settleDeclaredProfile(
                    $case,
                    $profile,
                    (int) $request->user('api')->id,
                    ['purchase'],
                    true,
                );
                $this->record($case, $request, 'vehicle_purchase_profile_updated', [
                    'reason' => $reason,
                    'changed_fields' => array_keys($profileUpdates),
                ]);
            }

            TenantDB::table('vehicle_update_requests')->insert([
                'tenant_id' => $tenantId,
                'request_key' => $requestKey,
                'intent_sha256' => $intentHash,
                'repasse_case_id' => $case,
                'created_by' => $request->user('api')->id,
                'created_at' => now(),
            ]);
            return $profileUpdates !== [];
        });

        return response()->json([
            'data' => $this->details($case),
            'changed' => $changed,
        ])->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request, int $case): JsonResponse
    {
        $this->rejectUnknown($request, ['confirmed', 'reason']);
        $data = $request->validate([
            'confirmed' => ['required', 'accepted'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        $actor = $request->user('api');

        DB::transaction(function () use ($request, $case, $data, $actor): void {
            \App\Services\WorkspacePilot::guardSecondaryWrite($actor, 'cases.manage');
            $current = TenantDB::table('repasse_cases')
                ->where('id', $case)
                ->whereNull('admin_deleted_at')
                ->lockForUpdate()
                ->first();
            if (!$current)
                abort(404);

            $isOwner = (int) $current->created_by === (int) $actor->id;
            $isTenantAdmin = $actor->roles()
                ->where('roles.tenant_id', (int) $current->tenant_id)
                ->where('roles.slug', 'tenant_admin')
                ->exists();
            $isPlatformAdmin = \App\Services\WorkspacePilot::isOperator($actor);
            abort_unless(
                $isOwner || $isTenantAdmin || $isPlatformAdmin,
                403,
                'Somente o usuário que cadastrou o veículo ou um administrador pode excluí-lo.'
            );

            abort_if(
                DB::table('vehicle_society_agreements')
                    ->where('tenant_id', $current->tenant_id)
                    ->where('vehicle_id', $case)
                    ->whereIn('state', ['pending', 'active'])
                    ->exists(),
                422,
                'Resolva a sociedade antes de remover o veículo.'
            );

            $deletedAt = now();
            $reason = trim((string) ($data['reason'] ?? ''));
            if ($reason === '') {
                $reason = $isOwner
                    ? 'Exclusão confirmada pelo usuário que cadastrou o veículo.'
                    : 'Exclusão confirmada por administrador da empresa.';
            }

            TenantDB::table('repasse_cases')->where('id', $case)->update([
                'admin_deleted_at' => $deletedAt,
                'admin_deleted_by' => $actor->id,
                'admin_deletion_reason' => $reason,
                'updated_at' => $deletedAt,
            ]);

            DB::table('vehicle_access_grants')
                ->where('vehicle_id', $case)
                ->where('status', 'active')
                ->whereNull('revoked_at')
                ->update([
                    'status' => 'revoked',
                    'revoked_at' => $deletedAt,
                    'updated_at' => $deletedAt,
                ]);
            DB::table('vehicle_collaboration_requests')
                ->where('vehicle_id', $case)
                ->where('status', 'pending')
                ->update([
                    'status' => 'revoked',
                    'resolved_at' => $deletedAt,
                    'updated_at' => $deletedAt,
                ]);
            DB::table('collab_conversation_members')
                ->whereIn('conversation_id', DB::table('collab_conversations')
                    ->where('vehicle_id', $case)->select('id'))
                ->whereNull('removed_at')
                ->update([
                    'removed_at' => $deletedAt,
                    'updated_at' => $deletedAt,
                ]);

            TenantDB::table('repasse_case_events')->insert([
                'repasse_case_id' => $case,
                'actor_user_id' => $actor->id,
                'event_type' => 'vehicle_deleted',
                'details' => json_encode([
                    'reason' => $reason,
                    'previous_status' => $current->status,
                    'owner_id' => $current->created_by,
                    'deleted_by_role' => $isOwner ? 'owner' : 'administrator',
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'created_at' => $deletedAt,
            ]);
        });

        return response()->json([
            'deleted' => true,
            'soft_delete' => true,
            'id' => $case,
        ])->header('Cache-Control', 'no-store');
    }

    public function attach(Request $request, int $case): JsonResponse
    {
        // Check access before validating a supplied participant ID.
        abort_unless($request->user('api')->hasPermission('parties.manage'), 403);
        $this->rejectUnknown($request, ['party_id', 'description']);
        $data = $request->validate([
            'party_id' => ['required', 'integer', Rule::exists('parties', 'id')->where('tenant_id', \App\Support\TenantContext::requireId())],
            'description' => ['nullable', 'string', 'max:180'],
        ]);
        DB::transaction(function () use ($request, $case, $data): void {
            \App\Services\WorkspacePilot::guardSecondaryWrite($request->user('api'), 'cases.manage');
            if ((int) $request->user('api')->tenant_id !== \App\Support\TenantContext::requireId()) {
                abort_unless($request->user('api')->hasPermission('parties.manage'), 403);
            }
            $current = TenantDB::table('repasse_cases')->where('id', $case)->whereNull('admin_deleted_at')->lockForUpdate()->first();
            if (!$current)
                abort(404);
            \App\Services\VehicleSociety::assertMutable((int) $current->tenant_id, $case);
            if ($current->status !== 'draft') {
                throw ValidationException::withMessages(['status' => 'Dossiê arquivado.']);
            }
            $party = TenantDB::table('parties')->where('id', $data['party_id'])->lockForUpdate()->first();
            if (!$party || !$party->is_active) {
                throw ValidationException::withMessages(['party_id' => 'Cadastro deve estar ativo.']);
            }
            if (
                TenantDB::table('repasse_case_parties')->where('repasse_case_id', $case)
                    ->where('party_id', $data['party_id'])->exists()
            ) {
                throw ValidationException::withMessages(['party_id' => 'Cadastro já associado.']);
            }
            TenantDB::table('repasse_case_parties')->insert([
                'repasse_case_id' => $case,
                'party_id' => $data['party_id'],
                'description' => $data['description'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->record($case, $request, 'party_attached');
        });
        return response()->json(['data' => $this->details($case)], 201)
            ->header('Cache-Control', 'no-store');
    }

    public function detach(Request $request, int $case, int $party): JsonResponse
    {
        abort_unless($request->user('api')->hasPermission('parties.manage'), 403);
        DB::transaction(function () use ($request, $case, $party): void {
            \App\Services\WorkspacePilot::guardSecondaryWrite($request->user('api'), 'cases.manage');
            if ((int) $request->user('api')->tenant_id !== \App\Support\TenantContext::requireId()) {
                abort_unless($request->user('api')->hasPermission('parties.manage'), 403);
            }
            $current = TenantDB::table('repasse_cases')->where('id', $case)->whereNull('admin_deleted_at')->lockForUpdate()->first();
            if (!$current)
                abort(404);
            \App\Services\VehicleSociety::assertMutable((int) $current->tenant_id, $case);
            if ($current->status !== 'draft') {
                throw ValidationException::withMessages(['status' => 'Dossiê arquivado.']);
            }
            $payerReferenced = TenantDB::table('repasse_settlements')
                ->where('repasse_case_id', $case)->where('status', '!=', 'cancelled')
                ->where('payer_party_id', $party)->exists();
            $beneficiaryReferenced = TenantDB::table('repasse_settlement_lines as l')
                ->join('repasse_settlements as s', 's.id', '=', 'l.settlement_id')
                ->where('s.repasse_case_id', $case)->where('s.status', '!=', 'cancelled')
                ->where('l.beneficiary_party_id', $party)->exists();
            if ($payerReferenced || $beneficiaryReferenced) {
                throw ValidationException::withMessages([
                    'party_id' => 'Participante vinculado a repasse em andamento. Cancele o rascunho ou a obrigação antes de desvincular.',
                ]);
            }
            $deleted = TenantDB::table('repasse_case_parties')->where('repasse_case_id', $case)
                ->where('party_id', $party)->delete();
            if (!$deleted)
                abort(404);
            $this->record($case, $request, 'party_detached');
        });
        return response()->json(['data' => $this->details($case)])
            ->header('Cache-Control', 'no-store');
    }

    public function events(Request $request, int $case): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        if (!TenantDB::table('repasse_cases')->where('id', $case)->whereNull('admin_deleted_at')->exists())
            abort(404);
        return response()->json([
            'events' => TenantDB::table('repasse_case_events')->where('repasse_case_id', $case)
                ->select('id', 'event_type', 'actor_user_id', 'created_at')
                ->orderByDesc('id')->paginate(15),
        ])->header('Cache-Control', 'no-store');
    }

    private function details(int $id): array
    {
        $case = TenantDB::table('repasse_cases')->where('id', $id)->whereNull('admin_deleted_at')->first();
        if (!$case)
            abort(404);
        $canParties = request()->user('api')?->hasPermission('parties.manage') === true;
        $partyEditable = $canParties && $case->status === 'draft' && !DB::table('vehicle_society_closeouts')->where('tenant_id', $case->tenant_id)->where('vehicle_id', $id)->whereIn('state', ['pending', 'confirmed', 'reopening'])->exists();
        $parties = $canParties ? TenantDB::table('repasse_case_parties as cp')
            ->join('parties as p', 'p.id', '=', 'cp.party_id')
            ->where('cp.repasse_case_id', $id)
            ->select('cp.party_id', 'cp.description', 'p.name', 'p.type', 'p.is_active', 'p.is_supplier')
            ->orderBy('cp.id')->get()->map(fn($p) => [
                'party_id' => $p->party_id,
                'description' => $p->description,
                'name' => $p->name,
                'type' => $p->type,
                'is_active' => (bool) $p->is_active,
                'is_supplier' => (bool) $p->is_supplier,
            ]) : [];
        $imageDocumentId = TenantDB::table('repasse_case_evidence')
            ->where('repasse_case_id', $id)
            ->whereNull('archived_at')
            ->where('mime', 'like', 'image/%')
            ->where(function ($query): void {
                $query->where('document_type', 'foto_veiculo')->orWhereNull('document_type');
            })
            ->orderByDesc('is_cover')
            ->orderByDesc('id')
            ->value('id');
        return [
            'id' => $case->id,
            'title' => $case->title,
            'description' => $case->description,
            'created_by' => $case->created_by === null ? null : (int) $case->created_by,
            'status' => $case->status,
            'operational_status' => $case->operational_status ?? 'ready_for_sale',
            'created_at' => $case->created_at,
            'updated_at' => $case->updated_at,
            'parties' => $parties,
            'party_management' => ['visible' => $canParties, 'editable' => $partyEditable],
            'plate' => $case->plate,
            'purpose' => $case->purpose,
            'chassis' => $case->chassis,
            'brand' => $case->brand,
            'model' => $case->model,
            'model_year' => $case->model_year,
            'vehicle_type' => $case->vehicle_type,
            'vehicle_version' => $case->vehicle_version,
            'fipe_code' => $case->fipe_code,
            'fipe_reference_month' => $case->fipe_reference_month,
            'fipe_price_cents' => $case->fipe_price_cents,
            'fipe_source' => $case->fipe_source,
            'fipe_queried_at' => $case->fipe_queried_at,
            'odometer_at_purchase_km' => $case->odometer_at_purchase_km === null
                ? null : (int) $case->odometer_at_purchase_km,
            'odometer_at_sale_km' => $case->odometer_at_sale_km === null
                ? null : (int) $case->odometer_at_sale_km,
            'fuel_type' => $case->fuel_type,
            'purchase_location' => $case->purchase_location,
            'seller_name' => $case->seller_name,
            'buyer_name' => $case->buyer_name,
            'buyer_cpf' => $case->buyer_cpf,
            'buyer_phone' => $case->buyer_phone,
            'purchased_on' => $case->purchased_on,
            'delivered_on' => $case->delivered_on,
            'sold_on' => $case->sold_on,
            'purchase_amount_cents' => $case->purchase_amount_cents,
            'sale_amount_cents' => $case->sale_amount_cents,
            'image_document_id' => $imageDocumentId === null ? null : (int) $imageDocumentId,
        ];
    }

    /**
     * Modificações de compra/venda depois da aprovação exigem estorno e
     * cancelamento explícitos. Nunca recalcule obrigações aprovadas em silêncio.
     */
    private function assertNoApprovedSettlement(int $case): void
    {
        if (
            TenantDB::table('repasse_settlements')->where('repasse_case_id', $case)
                ->where('status', 'approved')->exists()
        ) {
            throw ValidationException::withMessages([
                'sale_amount_cents' => 'Há distribuição aprovada vinculada a este veículo. Estorne as parcelas e cancele a distribuição antes de alterar compra ou venda.',
            ]);
        }
    }

    private function assertSaleCoherence(
        ?string $soldOn,
        ?string $purchasedOn,
        int|string|null $saleCents
    ): void {
        if ($soldOn === null) {
            return; // An undated sale amount remains a projection, not a recorded sale.
        }
        if ($soldOn > now()->toDateString()) {
            throw ValidationException::withMessages([
                'sold_on' => 'A venda realizada não pode ter data futura.',
            ]);
        }
        if ($saleCents === null || (int) $saleCents < 1) {
            throw ValidationException::withMessages([
                'sale_amount_cents' => 'Informe um valor de venda maior que zero para registrar a venda.',
            ]);
        }
        if ($purchasedOn !== null && $soldOn < $purchasedOn) {
            throw ValidationException::withMessages([
                'sold_on' => 'A venda não pode ter data anterior à compra.',
            ]);
        }
    }

    private function rejectUnknown(Request $request, array $allowed): void
    {
        $unknown = array_diff(array_keys($request->all()), $allowed);
        if ($unknown !== []) {
            throw ValidationException::withMessages(
                array_fill_keys($unknown, 'Campo não permitido neste módulo.')
            );
        }
    }

    private function record(int $case, Request $request, string $event, array $details = []): void
    {
        TenantDB::table('repasse_case_events')->insert([
            'repasse_case_id' => $case,
            'actor_user_id' => $request->user('api')->id,
            'event_type' => $event,
            'details' => $details === []
                ? null
                : json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);
    }
}
