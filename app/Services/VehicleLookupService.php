<?php

namespace App\Services;

use App\Support\TenantContext;
use App\Support\TenantDB;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class VehicleLookupService
{
    private const FIPE_URL = 'https://fipe.parallelum.com.br/api/v2';
    private const PLATE_URL = 'https://api.placafipe.com.br/getplacafipe';

    public function __construct(
        private readonly VehicleCatalogStore $catalogStore,
        private readonly LookupCreditService $lookupCredits,
        private readonly LookupProviderRegistry $lookupProviders,
        private readonly VehicleLookupSnapshotService $snapshots,
    ) {}

    public static function normalizePlate(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $plate = preg_replace('/[^A-Z0-9]/', '', strtoupper($value));
        return preg_match('/^[A-Z]{3}(?:[0-9]{4}|[0-9][A-Z][0-9]{2})$/', $plate) ? $plate : null;
    }

    public function plate(
        string $plate,
        int $userId,
        ?string $requestKey = null,
        bool $refresh = false,
        ?int $vehicleId = null,
    ): array
    {
        $this->assertVehicleBelongsToTenant($vehicleId);
        $hasStoredSnapshot = ! $refresh && $this->snapshots->latest(
            TenantContext::requireId(),
            'plate_registration',
            hash('sha256', 'plate_registration|'.$plate),
            $vehicleId,
        ) !== null;

        // Once a result exists in the permanent history, keep reading it
        // through the metered path even if the product/provider is disabled.
        // This preserves access to already paid/consumed data without allowing
        // a disabled product to execute a new provider call.
        if ($this->lookupCredits->hasProduct('plate_registration')
            || $this->lookupCredits->isMetered('plate_registration')
            || $hasStoredSnapshot) {
            return $this->meteredPlate($plate, $userId, $requestKey, $refresh, $vehicleId);
        }

        return $this->legacyPlate($plate, $userId, $refresh, $vehicleId);
    }

    public function paid(
        string $productCode,
        string $value,
        int $userId,
        ?string $requestKey = null,
        bool $refresh = false,
        ?int $vehicleId = null,
    ): array
    {
        $this->assertVehicleBelongsToTenant($vehicleId);
        $run = $this->lookupCredits->run($productCode, $value, $userId,
            fn (object $product): array => $this->lookupProviders->lookup($product, $value),
            $requestKey, $refresh, $vehicleId);
        if ($run['status'] !== 'matched') {
            return [
                'status' => $run['status'],
                'product' => $productCode,
                'data' => null,
                'message' => $run['message'] ?? 'Consulta indisponível.',
                'consumption' => $run['consumption'] ?? null,
                'lookup' => $run['lookup'] ?? null,
            ];
        }

        return [
            'status' => 'matched',
            'product' => $productCode,
            'data' => $run['payload'],
            'consumption' => $run['consumption'],
            'lookup' => $run['lookup'] ?? null,
        ];
    }

    public function history(
        string $productCode,
        string $value,
        ?int $vehicleId = null,
    ): array {
        $this->assertVehicleBelongsToTenant($vehicleId);
        $normalized = $productCode === 'plate_registration'
            ? self::normalizePlate($value)
            : strtoupper(trim($value));
        if ($normalized === null || $normalized === '') {
            return ['status' => 'invalid', 'items' => [], 'message' => 'Informe um identificador válido.'];
        }

        $tenant = TenantContext::requireId();
        $inputHash = hash('sha256', $productCode.'|'.$normalized);

        return [
            'status' => 'ok',
            'product' => $productCode,
            'value' => $normalized,
            'items' => $this->snapshots->history($tenant, $productCode, $inputHash, $vehicleId),
        ];
    }

    private function meteredPlate(
        string $plate,
        int $userId,
        ?string $requestKey = null,
        bool $refresh = false,
        ?int $vehicleId = null,
    ): array
    {
        $run = $this->lookupCredits->run('plate_registration', $plate, $userId,
            fn (object $product): array => $this->lookupProviders->lookup($product, $plate),
            $requestKey, $refresh, $vehicleId);
        if ($run['status'] === 'credit_required') {
            return [
                'status' => 'credit_required', 'plate' => $plate, 'vehicle' => null,
                'quote' => null, 'alternatives' => [], 'message' => $run['message'],
                'consumption' => $run['consumption'], 'lookup' => $run['lookup'] ?? null,
            ];
        }
        if ($run['status'] === 'not_found') {
            return ['status' => 'not_found', 'plate' => $plate, 'vehicle' => null,
                'quote' => null, 'alternatives' => [], 'message' => 'Placa não encontrada.',
                'consumption' => $run['consumption'] ?? null, 'lookup' => $run['lookup'] ?? null];
        }
        if ($run['status'] !== 'matched' || ! is_array($run['payload'] ?? null)) {
            return ['status' => 'unavailable', 'plate' => $plate, 'vehicle' => null,
                'quote' => null, 'alternatives' => [],
                'message' => $run['message'] ?? 'Consulta indisponível no momento. Continue pelo cadastro guiado.',
                'consumption' => $run['consumption'] ?? null, 'lookup' => $run['lookup'] ?? null];
        }

        return $this->formatPlateResult(
            $plate,
            $userId,
            $run['payload'],
            $run['consumption'] ?? null,
            $run['lookup'] ?? null,
            'lookup_provider',
        );
    }

    private function formatPlateResult(
        string $plate,
        int $userId,
        array $payload,
        ?array $consumption,
        ?array $lookup,
        string $fipeSource,
    ): array {
        $raw = $this->platePayload($payload);
        $vehicle = [
            'brand' => $this->safeText($raw['marca'] ?? null, 100),
            'model' => $this->safeText($raw['modelo'] ?? null, 120),
            'version' => $this->safeText($raw['versao'] ?? null, 180),
            'model_year' => $this->validYear($raw['ano_modelo'] ?? null),
            'vehicle_type' => null,
        ];
        $fipe = is_array($raw['fipe'] ?? null) ? $raw['fipe'] : [];
        $alternatives = is_array($fipe['versoes'] ?? null) ? $fipe['versoes'] : [];
        $quote = null;
        $fipeValue = $this->moneyNumber($fipe['valor'] ?? null);
        if ($alternatives === [] && is_string($fipe['codigo'] ?? null)
            && preg_match('/^[0-9]{6}-[0-9]$/', $fipe['codigo'])
            && $fipeValue !== null && $fipeValue > 0 && is_string($fipe['referencia'] ?? null)
            && $vehicle['brand'] && $vehicle['model'] && $vehicle['model_year']) {
            $quote = $this->issueQuote($userId, [
                'brand' => $vehicle['brand'], 'model' => $vehicle['model'],
                'model_year' => $vehicle['model_year'], 'vehicle_type' => null,
                'vehicle_version' => $vehicle['version'], 'fipe_code' => $fipe['codigo'],
                'fipe_price_cents' => (int) round($fipeValue * 100),
                'fipe_reference_month' => $this->safeText($fipe['referencia'], 60),
                'fipe_source' => $fipeSource,
            ]);
        }
        return ['status' => $alternatives !== [] ? 'ambiguous' : 'matched',
            'plate' => $plate, 'vehicle' => $vehicle, 'quote' => $quote,
            'alternatives' => array_slice(array_map(fn ($item) => [
                'label' => $this->safeText($item['versao'] ?? $item['modelo'] ?? null, 180),
            ], array_filter($alternatives, 'is_array')), 0, 15),
            'consumption' => $consumption,
            'lookup' => $lookup,
        ];
    }

    private function legacyPlate(
        string $plate,
        int $userId,
        bool $refresh = false,
        ?int $vehicleId = null,
    ): array {
        $tenant = TenantContext::requireId();
        $inputHash = hash('sha256', 'plate_registration|'.$plate);

        // A leitura normal sempre parte do histórico permanente. O cache abaixo
        // existe apenas para reduzir latência no primeiro preenchimento legado.
        if (! $refresh) {
            $stored = $this->snapshots->latest($tenant, 'plate_registration', $inputHash, $vehicleId);
            if ($stored !== null) {
                return $this->formatPlateResult(
                    $plate,
                    $userId,
                    $this->snapshots->payload($stored),
                    null,
                    $this->snapshots->metadata($stored, true, $vehicleId),
                    'placaefipe',
                );
            }
        }

        $secret = (string) config('services.vehicle_plate.token');
        if ($secret === '') {
            return ['status' => 'unavailable', 'plate' => $plate, 'vehicle' => null,
                'quote' => null, 'alternatives' => [], 'message' => 'Consulta por placa ainda não configurada. Você pode escolher o veículo manualmente.'];
        }

        try {
            $key = 'vehicle-plate:v1:'.$tenant.':'.hash('sha256', $plate);
            $data = $refresh ? null : Cache::get($key);
            if (! is_array($data) || ! isset($data['status'])) {
                $response = Http::acceptJson()->asJson()->connectTimeout(2)->timeout(6)
                    ->withoutRedirecting()->post(self::PLATE_URL, [
                        'placa' => $plate,
                        'token' => $secret,
                    ]);
                $json = $response->json();
                if (! $response->successful() || ! is_array($json) || $this->placaFipeReportedFailure($json)) {
                    throw new \RuntimeException('Plate provider unavailable');
                }
                // Persiste os campos veiculares úteis (motor, Renavam etc.)
                // sem dados pessoais, usando a mesma política dos provedores
                // configuráveis. O histórico deixa de depender do TTL.
                $data = [
                    'status' => 'matched',
                    'response' => $this->lookupProviders->sanitizePayload($json),
                ];
                Cache::put($key, $data, now()->addHours(6));
            }

            if (($data['status'] ?? null) === 'not_found') {
                $snapshot = $this->snapshots->store(
                    $tenant,
                    $userId,
                    'plate_registration',
                    $plate,
                    $inputHash,
                    [],
                    'placaefipe',
                    null,
                    null,
                    $vehicleId,
                    'not_found',
                );

                return [
                    'status' => 'not_found',
                    'plate' => $plate,
                    'vehicle' => null,
                    'quote' => null,
                    'alternatives' => [],
                    'message' => 'Placa não encontrada.',
                    'lookup' => $this->snapshots->metadata($snapshot, false, $vehicleId),
                ];
            }

            $payload = is_array($data['response'] ?? null) ? $data['response'] : null;
            if ($payload === null) {
                throw new \RuntimeException('Plate provider returned an invalid payload');
            }

            $snapshot = $this->snapshots->store(
                $tenant,
                $userId,
                'plate_registration',
                $plate,
                $inputHash,
                $payload,
                'placaefipe',
                null,
                null,
                $vehicleId,
            );

            return $this->formatPlateResult(
                $plate,
                $userId,
                $payload,
                null,
                $this->snapshots->metadata($snapshot, false, $vehicleId),
                'placaefipe',
            );
        } catch (\Throwable) {
            return ['status' => 'unavailable', 'plate' => $plate, 'vehicle' => null,
                'quote' => null, 'alternatives' => [], 'message' => 'Consulta indisponível no momento. Continue pelo cadastro guiado.'];
        }
    }

    private function platePayload(array $payload): array
    {
        $raw = $this->unwrapPayload($payload);
        $vehicle = $payload['informacoes_veiculo'] ?? $raw['informacoes_veiculo'] ?? [];
        if (is_array($vehicle)) {
            $raw = array_merge($raw, $vehicle);
        }
        $fipe = $raw['fipe'] ?? $payload['fipe'] ?? $raw['fipe_data'] ?? $payload['fipe_data'] ?? [];
        $fipe = $this->normalizeFipePayload($fipe);
        return [
            'marca' => $raw['marca'] ?? $raw['brand'] ?? $raw['marca_modelo'] ?? null,
            'modelo' => $raw['modelo'] ?? $raw['model'] ?? null,
            'versao' => $raw['versao'] ?? $raw['version'] ?? null,
            'ano_modelo' => $raw['ano_modelo'] ?? $raw['anoModelo'] ?? $raw['model_year'] ?? $raw['ano'] ?? null,
            'fipe' => [
                'codigo' => $fipe['codigo'] ?? $fipe['code'] ?? $fipe['codeFipe'] ?? null,
                'valor' => $fipe['valor'] ?? $fipe['price'] ?? $fipe['preco'] ?? null,
                'referencia' => $fipe['referencia'] ?? $fipe['referenceMonth'] ?? $fipe['reference'] ?? null,
                'versoes' => is_array($fipe['versoes'] ?? null) ? $fipe['versoes'] : [],
            ],
        ];
    }

    private function normalizeFipePayload(mixed $value): array
    {
        if (! is_array($value)) return [];
        $rows = array_is_list($value) ? $value : ($value['dados'] ?? null);
        if (! is_array($rows)) return $value;
        if (! array_is_list($rows)) $rows = [$rows];
        $rows = array_values(array_filter($rows, 'is_array'));
        if ($rows === []) return [];
        $first = $rows[0];
        $versions = array_values(array_map(fn (array $row): array => [
            'versao' => $row['versao'] ?? $row['version'] ?? $row['modelo'] ?? null,
            'modelo' => $row['modelo'] ?? $row['model'] ?? null,
        ], $rows));

        return [
            'codigo' => $first['codigo'] ?? $first['codigo_fipe'] ?? $first['codigoFipe'] ?? null,
            'valor' => $first['valor'] ?? $first['preco'] ?? $first['price'] ?? null,
            'referencia' => $first['referencia'] ?? $first['mes_referencia'] ?? $first['mesReferencia'] ?? null,
            'versoes' => count($versions) > 1 ? $versions : [],
        ];
    }

    private function placaFipeReportedFailure(array $json): bool
    {
        if (! array_key_exists('codigo', $json) || ! is_numeric($json['codigo'])) {
            return false;
        }

        return ! in_array((int) $json['codigo'], [1, 22], true);
    }

    private function unwrapPayload(array $payload, int $depth = 0): array
    {
        if ($depth > 3) return $payload;
        foreach (['data', 'resultado', 'result', 'vehicle', 'veiculo', 'placa', 'basico', 'dados'] as $key) {
            $value = $payload[$key] ?? null;
            if (is_array($value) && ! array_is_list($value)) {
                return $this->unwrapPayload($value, $depth + 1);
            }
            if (is_array($value) && array_is_list($value) && isset($value[0]) && is_array($value[0])) {
                return $this->unwrapPayload($value[0], $depth + 1);
            }
        }
        return $payload;
    }

    private function moneyNumber(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) return (float) $value;
        if (! is_string($value) || trim($value) === '') return null;
        $value = preg_replace('/[^0-9,.]/', '', $value);
        if ($value === '') return null;
        if (str_contains($value, ',') && str_contains($value, '.')) {
            $value = str_replace('.', '', $value);
            $value = str_replace(',', '.', $value);
        } elseif (str_contains($value, ',')) {
            $value = str_replace(',', '.', $value);
        }
        return is_numeric($value) ? (float) $value : null;
    }

    public function catalog(string $type, string $resource, ?string $brand = null,
        ?string $year = null, ?string $family = null): array
    {
        $local = $this->catalogStore->catalog($type, $resource, $brand, $year, $family);
        if ($local !== null) return $local;

        if ($this->catalogStore->provider() === 'apifipe') {
            try {
                return app(VehicleCatalogSyncService::class)->catalog($type, $resource, $brand, $year, $family);
            } catch (\Throwable) {
                return ['status' => 'unavailable', 'items' => [],
                    'message' => 'Catálogo FIPE indisponível. Utilize o preenchimento manual.'];
            }
        }

        if ($resource === 'years' && $brand && $family) {
            return $this->catalogYearsForFamily($type, $brand, $family);
        }

        $path = match ($resource) {
            'brands' => "/$type/brands",
            'models' => "/$type/brands/$brand/models",
            'years' => "/$type/brands/$brand/years",
            'versions' => "/$type/brands/$brand/years/$year/models",
            default => throw new \InvalidArgumentException('Recurso inválido'),
        };
        try {
            // Catálogo impessoal; cache global limitado, nunca cachear dados de placa aqui.
            $items = Cache::remember('vehicle-fipe:v2:'.$path, now()->addHours(12),
                fn () => $this->get($path));
            $items = array_slice($items, 0, 3000);
            $this->catalogStore->importRemoteList($type, $resource, $brand, $year, $items);
            if ($resource === 'models') {
                $names = [];
                foreach ($items as $item) {
                    if (! is_array($item)) continue;
                    $label = $this->family((string) ($item['name'] ?? ''));
                    if ($label !== '') $names[$label] = ['id' => $label, 'label' => $label];
                }
                $result = array_values($names);
            } else {
                $result = [];
                foreach ($items as $item) {
                    if (! is_array($item)) continue;
                    $label = $this->safeText($item['name'] ?? null, 180);
                    $id = (string) ($item['code'] ?? '');
                    if ($id === '' || ! $label) continue;
                    if ($resource === 'versions' && $this->family($label) !== $family) continue;
                    $result[] = ['id' => $id, 'label' => $label];
                }
            }
            usort($result, fn ($a, $b) => strnatcasecmp($a['label'], $b['label']));
            return ['status' => 'ok', 'items' => $result];
        } catch (\Throwable) {
            return ['status' => 'unavailable', 'items' => [],
                'message' => 'Catálogo indisponível. Utilize o preenchimento manual.'];
        }
    }

    private function catalogYearsForFamily(string $type, string $brand, string $family): array
    {
        $family = $this->family($family);
        $modelsPath = "/$type/brands/$brand/models";

        try {
            $models = Cache::remember('vehicle-fipe:v2:'.$modelsPath, now()->addHours(12),
                fn () => $this->get($modelsPath));
            $this->catalogStore->importModels($type, $brand, $models);
            $modelCodes = [];
            $modelNames = [];
            foreach ($models as $model) {
                if (! is_array($model) || $this->family((string) ($model['name'] ?? '')) !== $family) {
                    continue;
                }
                $code = (string) ($model['code'] ?? '');
                if ($code !== '') {
                    $modelCodes[$code] = true;
                    $modelNames[$code] = (string) ($model['name'] ?? $code);
                }
            }

            if ($modelCodes === []) {
                return ['status' => 'ok', 'items' => []];
            }

            $yearsByModel = Cache::remember(
                'vehicle-fipe:v3:family-years-by-model:'.hash('sha256', $type.'|'.$brand.'|'.$family),
                now()->addHours(12),
                fn () => $this->fetchFamilyYearsByModel($type, $brand, array_keys($modelCodes))
            );
            $items = [];
            foreach ($yearsByModel as $modelCode => $years) {
                $this->catalogStore->importModelYears($type, $brand, (string) $modelCode,
                    $years, $modelNames[(string) $modelCode] ?? (string) $modelCode);
                foreach ($years as $item) {
                    if (! is_array($item)) continue;
                    $label = $this->safeText($item['name'] ?? null, 180);
                    $id = (string) ($item['code'] ?? '');
                    if ($id !== '' && $label) $items[$id] = ['id' => $id, 'label' => $label];
                }
            }
            usort($items, fn ($a, $b) => strnatcasecmp($a['label'], $b['label']));
            return ['status' => 'ok', 'items' => $items];
        } catch (\Throwable) {
            return ['status' => 'unavailable', 'items' => [],
                'message' => 'Catálogo indisponível. Utilize o preenchimento manual.'];
        }
    }

    /** @return array<string, array<int, array{code: string, name: string}>> */
    private function fetchFamilyYearsByModel(string $type, string $brand, array $modelCodes): array
    {
        $token = (string) config('services.vehicle_fipe.token');
        $responses = Http::pool(function (Pool $pool) use ($type, $brand, $modelCodes, $token) {
            $requests = [];
            foreach ($modelCodes as $modelCode) {
                $request = $pool->as((string) $modelCode)
                    ->acceptJson()->connectTimeout(2)->timeout(6)->withoutRedirecting();
                if ($token !== '') $request = $request->withHeaders(['X-Subscription-Token' => $token]);
                $requests[] = $request->get(self::FIPE_URL."/$type/brands/$brand/models/$modelCode/years");
            }
            return $requests;
        });

        $result = [];
        foreach (array_values($responses) as $index => $response) {
            $modelCode = (string) ($modelCodes[$index] ?? '');
            if ($modelCode === '') continue;
            $years = [];
            if (! $response->successful() || ! is_array($response->json())) continue;
            foreach ($response->json() as $item) {
                if (! is_array($item)) continue;
                $label = $this->safeText($item['name'] ?? null, 180);
                $id = (string) ($item['code'] ?? '');
                if ($id !== '' && $label) $years[] = ['code' => $id, 'name' => $label];
            }
            $result[$modelCode] = $years;
        }
        return $result;
    }

    public function quote(string $type, string $brand, string $model, string $year, int $userId): array
    {
        $local = $this->catalogStore->findQuote($type, $brand, $model, $year);
        if ($local !== null) {
            return ['status' => 'matched', 'quote' => $this->issueQuote($userId, $local)];
        }

        if ($this->catalogStore->provider() === 'apifipe') {
            try {
                $remote = app(VehicleCatalogSyncService::class)->quote($type, $brand, $model, $year);
                if (! $remote || ! $remote['brand'] || ! $remote['model'] || ! $remote['model_year']) {
                    return ['status' => 'unavailable'];
                }
                $this->catalogStore->importPrice($type, $brand, $model, $year, $remote);
                return ['status' => 'matched', 'quote' => $this->issueQuote($userId, $remote)];
            } catch (\Throwable) {
                return ['status' => 'unavailable', 'message' => 'Referência FIPE indisponível; cadastro manual permitido.'];
            }
        }

        try {
            $raw = $this->get("/$type/brands/$brand/models/$model/years/$year", false);
            if (! is_array($raw) || ! is_string($raw['price'] ?? null)
                || ! preg_match('/^[0-9]{6}-[0-9]$/', (string) ($raw['codeFipe'] ?? ''))
                || ! is_string($raw['referenceMonth'] ?? null)) {
                throw new \RuntimeException('Cotação inválida');
            }
            $digits = preg_replace('/[^0-9]/', '', $raw['price']);
            if (! $digits || ! ctype_digit($digits) || (int) $digits < 1) {
                throw new \RuntimeException('Preço inválido');
            }
            $quote = $this->issueQuote($userId, [
                'vehicle_type' => $type,
                'brand' => $this->safeText($raw['brand'] ?? null, 100),
                'model' => $this->safeText($raw['model'] ?? null, 120),
                'vehicle_version' => $this->safeText($raw['model'] ?? null, 180),
                'model_year' => $this->validYear($raw['modelYear'] ?? null),
                'fipe_code' => $raw['codeFipe'],
                'fipe_price_cents' => (int) $digits,
                'fipe_reference_month' => $this->safeText($raw['referenceMonth'], 60),
                'fipe_source' => 'parallelum',
            ]);
            if (! $quote['brand'] || ! $quote['model'] || ! $quote['model_year']) {
                return ['status' => 'unavailable'];
            }
            $this->catalogStore->importPrice($type, $brand, $model, $year, $quote);
            return ['status' => 'matched', 'quote' => $quote];
        } catch (\Throwable) {
            return ['status' => 'unavailable', 'message' => 'Referência FIPE indisponível; cadastro manual permitido.'];
        }
    }

    public function claimQuote(string $token, int $userId, array $vehicle): ?array
    {
        $quote = Cache::get('vehicle-quote:'.hash('sha256', $token));
        if (! is_array($quote) || ($quote['tenant_id'] ?? null) !== TenantContext::requireId()
            || ($quote['user_id'] ?? null) !== $userId) return null;
        foreach (['brand', 'model', 'model_year', 'vehicle_type', 'vehicle_version'] as $key) {
            // Ausência na cotação da placa não impede o operador de corrigir tipo ou versão.
            if (($quote[$key] ?? null) !== null
                && (string) ($vehicle[$key] ?? '') !== (string) $quote[$key]) return null;
        }
        return $quote;
    }

    private function issueQuote(int $userId, array $data): array
    {
        $token = Str::random(48);
        $quote = ['tenant_id' => TenantContext::requireId(), 'user_id' => $userId] + $data;
        Cache::put('vehicle-quote:'.hash('sha256', $token), $quote, now()->addMinutes(10));
        return $data + ['token' => $token];
    }

    private function get(string $path, bool $list = true): array
    {
        $http = Http::acceptJson()->connectTimeout(2)->timeout(6)->withoutRedirecting();
        $token = (string) config('services.vehicle_fipe.token');
        if ($token !== '') $http = $http->withHeaders(['X-Subscription-Token' => $token]);
        $response = $http->get(self::FIPE_URL.$path);
        if (! $response->successful() || ! is_array($response->json())) {
            throw new \RuntimeException('Catálogo FIPE não disponível');
        }
        $value = $response->json();
        if ($list && ! array_is_list($value)) throw new \RuntimeException('Formato de catálogo inválido');
        return $value;
    }

    private function safeText(mixed $value, int $limit): ?string
    {
        if (! is_string($value)) return null;
        $value = trim($value);
        return $value !== '' ? mb_substr($value, 0, $limit) : null;
    }

    private function validYear(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value >= 1900 && (int) $value <= 2100 ? (int) $value : null;
    }

    private function family(string $label): string
    {
        // Agrupamento de apresentação, sem supor correspondência entre versões.
        $words = preg_split('/\s+/u', mb_strtoupper(trim($label)));
        return mb_substr((string) ($words[0] ?? ''), 0, 60);
    }

    private function assertVehicleBelongsToTenant(?int $vehicleId): void
    {
        if ($vehicleId === null) {
            return;
        }

        abort_unless(
            TenantDB::table('repasse_cases')
                ->where('id', $vehicleId)
                ->whereNull('admin_deleted_at')
                ->exists(),
            404,
            'Veículo não encontrado nesta empresa.'
        );
    }
}
