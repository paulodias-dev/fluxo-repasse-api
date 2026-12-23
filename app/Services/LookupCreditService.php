<?php

namespace App\Services;

use App\Support\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class LookupCreditService
{
    public function __construct(private readonly LookupProviderRegistry $providers) {}

    public function isMetered(string $productCode): bool
    {
        try {
            return (bool) DB::table('lookup_products')->where('code', $productCode)->where('enabled', true)->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    /** @param callable(object):array $operation */
    public function run(string $productCode, string $input, int $userId, callable $operation, ?string $requestKey = null): array
    {
        $tenant = TenantContext::requireId();
        $product = $this->providers->product($productCode);
        if (! $product || ! (bool) $product->enabled) {
            return ['status' => 'unavailable', 'payload' => [], 'message' => 'Esta consulta não está disponível.'];
        }
        $provider = $this->providers->provider((string) $product->provider_code);
        if (! $provider || ! (bool) $provider->enabled) {
            return ['status' => 'unavailable', 'payload' => [], 'message' => 'Provedor de consulta não habilitado.'];
        }
        if ($provider->balance_units !== null
            && (float) $provider->low_balance_units > 0
            && (float) $provider->balance_units <= (float) $provider->low_balance_units) {
            return ['status' => 'unavailable', 'payload' => [], 'message' => 'Consulta temporariamente indisponível.'];
        }

        $normalized = trim($input);
        $inputHash = hash('sha256', $productCode.'|'.$normalized);
        $cacheKey = 'lookup:v1:'.$tenant.':'.$productCode.':'.$inputHash;
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && isset($cached['status'], $cached['payload'])) {
            return $cached + ['consumption' => $this->consumption($tenant, $productCode, 'cache', false)];
        }
        $persisted = $this->persistedCache($tenant, $productCode, $inputHash, (int) $product->cache_ttl_minutes);
        if ($persisted !== null) {
            Cache::put($cacheKey, $persisted, now()->addMinutes(max(1, (int) $product->cache_ttl_minutes)));

            return $persisted + ['consumption' => $this->consumption($tenant, $productCode, 'cache', false)];
        }

        $reservation = $this->reserve($tenant, $userId, $product, $normalized, $inputHash, $requestKey);
        if (! $reservation['allowed']) {
            if (isset($reservation['prior']) && is_array($reservation['prior'])) {
                return $reservation['prior'];
            }

            return [
                'status' => 'credit_required',
                'payload' => [],
                'message' => 'Não há cota ou crédito disponível para esta consulta.',
                'consumption' => $reservation['consumption'],
            ];
        }

        try {
            $result = $operation($product);
            $status = (string) ($result['status'] ?? 'unavailable');
            $payload = is_array($result['payload'] ?? null) ? $result['payload'] : [];
            $charge = $status === 'matched' || ($status === 'not_found' && (bool) $product->charge_on_not_found);
            $this->settle(
                $reservation,
                $result,
                $charge,
                in_array($status, ['matched', 'not_found'], true) ? $payload : null,
            );

            if ($status === 'matched' || ($status === 'not_found' && ! (bool) $product->charge_on_not_found)) {
                Cache::put($cacheKey, ['status' => $status, 'payload' => $payload], now()->addMinutes(max(1, (int) $product->cache_ttl_minutes)));
            }

            return [
                'status' => $status,
                'payload' => $payload,
                'message' => $result['message'] ?? null,
                'consumption' => $this->consumption($tenant, $productCode, $reservation['source'], $charge),
                'provider_request_id' => $result['provider_request_id'] ?? null,
            ];
        } catch (\Throwable $error) {
            $this->settle($reservation, ['error' => $error->getMessage()], false, null);

            return [
                'status' => 'unavailable',
                'payload' => [],
                'message' => 'Consulta indisponível no momento. Nenhum crédito foi consumido.',
                'consumption' => $this->consumption($tenant, $productCode, $reservation['source'], false),
            ];
        }
    }

    public function overview(?int $tenant = null): array
    {
        $tenant ??= TenantContext::requireId();
        try {
            $wallet = $this->wallet($tenant);
            $plan = CompanyPlan::forTenant($tenant);
            $products = DB::table('lookup_products')->where('enabled', true)->where('user_visible', true)->orderBy('sort_order')->get();
            $items = [];
            foreach ($products as $product) {
                $provider = $this->providers->provider((string) $product->provider_code);
                if (! $provider || ! $this->providers->available((string) $product->provider_code)) {
                    continue;
                }
                if ($provider->balance_units !== null
                    && (float) $provider->low_balance_units > 0
                    && (float) $provider->balance_units <= (float) $provider->low_balance_units) {
                    continue;
                }
                $entitlement = $plan?->id === null ? null : DB::table('lookup_plan_entitlements')
                    ->where('plan_id', $plan->id)->where('product_code', $product->code)->where('enabled', true)->first();
                $used = $this->includedUsed($tenant, (string) $product->code, $entitlement?->renewal_period);
                $included = (int) ($entitlement?->included_units ?? 0);
                $items[] = [
                    'code' => $product->code,
                    'name' => $product->name,
                    'description' => $product->description,
                    'enabled' => true,
                    'free_allowed' => (bool) $product->free_allowed,
                    'included_units' => $included,
                    'included_used' => $used,
                    'included_remaining' => max(0, $included - $used),
                    'renewal_period' => $entitlement?->renewal_period,
                    'sale_price_cents' => (int) $product->sale_price_cents,
                ];
            }

            return [
                'wallet' => [
                    'balance_units' => (int) $wallet->balance_units,
                    'reserved_units' => (int) $wallet->reserved_units,
                    'available_units' => max(0, (int) $wallet->balance_units - (int) $wallet->reserved_units),
                ],
                'products' => $items,
            ];
        } catch (\Throwable) {
            return ['wallet' => ['balance_units' => 0, 'reserved_units' => 0, 'available_units' => 0], 'products' => []];
        }
    }

    public function grant(int $tenant, int $units, int $actor, string $reason): array
    {
        abort_if($units < 1, 422, 'Informe uma quantidade positiva de créditos.');

        return DB::transaction(function () use ($tenant, $units, $actor, $reason): array {
            $wallet = $this->lockedWallet($tenant);
            DB::table('tenant_lookup_wallets')->where('id', $wallet->id)->update([
                'balance_units' => DB::raw('balance_units + '.(int) $units),
                'updated_at' => now(),
            ]);
            DB::table('lookup_wallet_ledger')->insert([
                'tenant_id' => $tenant,
                'actor_id' => $actor,
                'direction' => 'credit',
                'units' => $units,
                'source' => 'admin_grant',
                'reference' => Str::uuid()->toString(),
                'metadata' => json_encode(['reason' => $reason], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);

            return $this->overview($tenant);
        });
    }

    private function reserve(int $tenant, int $userId, object $product, string $input, string $hash, ?string $requestKey): array
    {
        return DB::transaction(function () use ($tenant, $userId, $product, $input, $hash, $requestKey): array {
            if ($requestKey) {
                $prior = DB::table('lookup_requests')->where('tenant_id', $tenant)->where('request_key', $requestKey)->lockForUpdate()->first();
                if ($prior && in_array($prior->status, ['succeeded', 'not_found'], true)) {
                    $payload = is_string($prior->response_summary)
                        ? json_decode($prior->response_summary, true)
                        : [];

                    return [
                        'allowed' => false,
                        'prior' => [
                            'status' => $prior->status === 'not_found' ? 'not_found' : 'matched',
                            'payload' => is_array($payload) ? $payload : [],
                            'message' => $prior->error_message,
                            'provider_request_id' => $prior->provider_request_id,
                            'consumption' => $this->consumption(
                                $tenant,
                                (string) $product->code,
                                $prior->consumption_source,
                                $prior->status === 'succeeded'
                            ),
                        ],
                    ];
                }
            }
            $wallet = $this->lockedWallet($tenant);
            $plan = CompanyPlan::forTenant($tenant);
            $entitlement = $plan?->id === null ? null : DB::table('lookup_plan_entitlements')
                ->where('plan_id', $plan->id)->where('product_code', $product->code)->where('enabled', true)->first();
            $period = $entitlement?->renewal_period === 'monthly' ? now()->format('Y-m') : 'lifetime';
            $used = $this->includedUsed($tenant, (string) $product->code, $period);
            $includedAvailable = (bool) $product->free_allowed && $entitlement && $used < (int) $entitlement->included_units;
            $source = $includedAvailable ? 'included' : 'wallet';
            $available = (int) $wallet->balance_units - (int) $wallet->reserved_units;
            if (! $includedAvailable && $available < 1) {
                return ['allowed' => false, 'consumption' => $this->consumption($tenant, $product->code, $source, false)];
            }

            $providerCost = $product->provider_cost_cents === null
                ? null
                : (int) $product->provider_cost_cents;

            $id = DB::table('lookup_requests')->insertGetId([
                'tenant_id' => $tenant,
                'user_id' => $userId,
                'product_code' => $product->code,
                'provider_code' => $product->provider_code,
                'normalized_input' => $input,
                'input_hash' => $hash,
                'request_key' => $requestKey ?: Str::uuid()->toString(),
                'status' => 'reserved',
                'consumption_source' => $source,
                'period_key' => $period,
                'units' => 1,
                'provider_cost_units' => $product->provider_cost_units,
                'provider_unit_cost_cents' => null,
                'provider_cost_cents' => $providerCost,
                'sale_price_cents' => $product->sale_price_cents,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($source === 'wallet') {
                DB::table('tenant_lookup_wallets')->where('id', $wallet->id)->update([
                    'reserved_units' => DB::raw('reserved_units + 1'),
                    'updated_at' => now(),
                ]);
            }

            return ['allowed' => true, 'id' => $id, 'source' => $source, 'tenant' => $tenant, 'product' => $product];
        }, 3);
    }

    private function settle(array $reservation, array $result, bool $charge, ?array $payload): void
    {
        DB::transaction(function () use ($reservation, $result, $charge, $payload): void {
            $request = DB::table('lookup_requests')->where('id', $reservation['id'])->lockForUpdate()->first();
            if (! $request || $request->status !== 'reserved') {
                return;
            }
            $status = ($result['status'] ?? null) === 'not_found'
                ? 'not_found'
                : ($charge ? 'succeeded' : 'failed');
            $update = [
                'status' => $status,
                'provider_request_id' => $result['provider_request_id'] ?? null,
                'response_hash' => $payload === null ? null : hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
                'response_summary' => $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR),
                'error_code' => $status === 'succeeded' ? null : (string) ($result['status'] ?? 'lookup_failed'),
                'error_message' => $status === 'succeeded' ? null : (string) ($result['message'] ?? 'Consulta não concluída.'),
                'updated_at' => now(),
            ];
            DB::table('lookup_requests')->where('id', $request->id)->update($update);
            if ($request->consumption_source !== 'wallet') {
                return;
            }
            $wallet = $this->lockedWallet((int) $request->tenant_id);
            $balance = (int) $wallet->balance_units;
            $reserved = max(0, (int) $wallet->reserved_units - 1);
            DB::table('tenant_lookup_wallets')->where('id', $wallet->id)->update([
                'reserved_units' => $reserved,
                'balance_units' => $charge ? max(0, $balance - 1) : $balance,
                'updated_at' => now(),
            ]);
            if ($charge) {
                DB::table('lookup_wallet_ledger')->insert([
                    'tenant_id' => $request->tenant_id,
                    'request_id' => $request->id,
                    'product_code' => $request->product_code,
                    'direction' => 'debit',
                    'units' => 1,
                    'source' => 'lookup_consumption',
                    'reference' => (string) $request->id,
                    'metadata' => json_encode([
                        'provider_cost_units' => $request->provider_cost_units,
                        'provider_unit_cost_cents' => $request->provider_unit_cost_cents,
                        'provider_cost_cents' => $request->provider_cost_cents,
                        'sale_price_cents' => $request->sale_price_cents,
                    ], JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ]);
            }
        }, 3);
    }

    private function lockedWallet(int $tenant): object
    {
        DB::table('tenant_lookup_wallets')->insertOrIgnore([
            'tenant_id' => $tenant,
            'balance_units' => 0,
            'reserved_units' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('tenant_lookup_wallets')->where('tenant_id', $tenant)->lockForUpdate()->firstOrFail();
    }

    private function wallet(int $tenant): object
    {
        return $this->lockedWallet($tenant);
    }

    private function includedUsed(int $tenant, string $productCode, ?string $period): int
    {
        $q = DB::table('lookup_requests')->where('tenant_id', $tenant)->where('product_code', $productCode)
            ->where('consumption_source', 'included')->where('status', 'succeeded');
        if ($period === 'monthly') {
            $q->where('period_key', now()->format('Y-m'));
        } else {
            $q->where('period_key', 'lifetime');
        }

        return (int) $q->count();
    }

    private function consumption(int $tenant, string $productCode, ?string $source, bool $charged): array
    {
        $wallet = DB::table('tenant_lookup_wallets')->where('tenant_id', $tenant)->first();
        $product = DB::table('lookup_products')->where('code', $productCode)->first();
        $plan = CompanyPlan::forTenant($tenant);
        $entitlement = $plan?->id === null ? null : DB::table('lookup_plan_entitlements')
            ->where('plan_id', $plan->id)->where('product_code', $productCode)->where('enabled', true)->first();
        $period = $entitlement?->renewal_period === 'monthly' ? 'monthly' : 'lifetime';
        $used = $this->includedUsed($tenant, $productCode, $period);
        $included = (int) ($entitlement?->included_units ?? 0);

        return [
            'source' => $source,
            'charged' => $charged,
            'wallet_available_units' => $wallet
                ? max(0, (int) $wallet->balance_units - (int) $wallet->reserved_units)
                : 0,
            'included_remaining' => max(0, $included - $used),
        ];
    }

    private function persistedCache(int $tenant, string $productCode, string $inputHash, int $ttlMinutes): ?array
    {
        $row = DB::table('lookup_requests')
            ->where('tenant_id', $tenant)
            ->where('product_code', $productCode)
            ->where('input_hash', $inputHash)
            ->whereIn('status', ['succeeded', 'not_found'])
            ->whereNotNull('response_summary')
            ->where('updated_at', '>=', now()->subMinutes(max(1, $ttlMinutes)))
            ->orderByDesc('id')
            ->first();
        if (! $row) {
            return null;
        }

        $payload = is_string($row->response_summary)
            ? json_decode($row->response_summary, true)
            : $row->response_summary;
        if (! is_array($payload)) {
            return null;
        }

        return [
            'status' => $row->status === 'not_found' ? 'not_found' : 'matched',
            'payload' => $payload,
            'message' => $row->error_message,
            'provider_request_id' => $row->provider_request_id,
        ];
    }
}
