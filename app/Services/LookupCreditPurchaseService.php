<?php

namespace App\Services;

use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One-time lookup credit purchases. The wallet is credited only after a
 * payment is fetched and verified from Mercado Pago; the redirect itself is
 * never treated as proof of payment.
 */
final class LookupCreditPurchaseService
{
    private const MAX_UNITS_PER_ORDER = 100;

    public function __construct(
        private readonly LookupCreditService $credits,
        private readonly LookupProviderRegistry $providers,
    ) {}

    public function catalog(int $tenant, User $actor): array
    {
        $overview = $this->credits->overview($tenant);
        $canManage = WorkspaceBillingAuthority::canManage($actor, $tenant);

        return [
            ...$overview,
            'can_manage' => $canManage,
            'checkout_available' => $canManage && $this->checkoutAvailable($actor, $tenant),
            'max_units_per_order' => self::MAX_UNITS_PER_ORDER,
        ];
    }

    /** @param array{product_code:string,units:int,request_key:string,expected_unit_price_cents:int} $data */
    public function checkout(Request $request, array $data): array
    {
        $tenant = TenantContext::requireId();
        $actor = $request->user('api');
        abort_unless($actor instanceof User, 401);
        abort_unless(WorkspaceBillingAuthority::canManage($actor, $tenant), 403);

        $order = DB::transaction(function () use ($request, $data, $tenant): object {
            $lockedActor = WorkspaceBillingAuthority::lock($request);
            DB::table('tenants')->where('id', $tenant)->lockForUpdate()->firstOrFail();

            $product = $this->saleableProduct((string) $data['product_code']);
            $unitPrice = (int) $product->sale_price_cents;
            abort_if($unitPrice !== (int) $data['expected_unit_price_cents'], 409, 'O preço do crédito mudou. Atualize o catálogo.');

            $existing = DB::table('lookup_credit_purchases')
                ->where('tenant_id', $tenant)
                ->where('request_key', $data['request_key'])
                ->lockForUpdate()
                ->first();
            if ($existing) {
                abort_unless(
                    $existing->product_code === $product->code
                        && (int) $existing->units === (int) $data['units']
                        && (int) $existing->unit_price_cents === $unitPrice,
                    409,
                    'A intenção de compra já foi usada com outros dados.',
                );

                return $existing;
            }

            abort_unless($this->checkoutAvailable($lockedActor, $tenant), 503, 'Compra de créditos temporariamente indisponível.');
            $gateway = $this->gateway($lockedActor, $tenant);
            $amount = $unitPrice * (int) $data['units'];
            $id = (string) Str::uuid();

            DB::table('lookup_credit_purchases')->insert([
                'id' => $id,
                'tenant_id' => $tenant,
                'actor_id' => $lockedActor->id,
                'product_code' => $product->code,
                'product_name_snapshot' => $product->name,
                'units' => (int) $data['units'],
                'unit_price_cents' => $unitPrice,
                'amount_cents' => $amount,
                'currency' => 'BRL',
                'environment' => $gateway->environment,
                'status' => 'pending',
                'request_key' => $data['request_key'],
                'metadata' => json_encode(['actor_id' => $lockedActor->id], JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return DB::table('lookup_credit_purchases')->where('id', $id)->firstOrFail();
        });

        if ($order->status !== 'pending' && $order->checkout_url) {
            return $this->checkoutResponse($order);
        }

        if ($order->checkout_url) {
            return $this->checkoutResponse($order);
        }

        $gateway = DB::table('saas_gateways')->where('environment', $order->environment)->firstOrFail();
        $backUrl = (string) $gateway->return_url;
        $payload = [
            'external_reference' => $order->id,
            'items' => [[
                'id' => $order->product_code,
                'title' => $order->product_name_snapshot,
                'description' => 'Créditos para consultas veiculares',
                'quantity' => (int) $order->units,
                'currency_id' => 'BRL',
                'unit_price' => ((int) $order->unit_price_cents) / 100,
            ]],
            'back_urls' => [
                'success' => $backUrl,
                'failure' => $backUrl,
                'pending' => $backUrl,
            ],
            'auto_return' => 'approved',
        ];
        $applicationUrl = (string) config('app.url');
        if (parse_url($applicationUrl, PHP_URL_SCHEME) === 'https') {
            $payload['notification_url'] = rtrim($applicationUrl, '/').'/api/v1/billing/notifications/'.$order->environment;
        }

        $remote = MercadoSubscriptions::call(
            $order->environment,
            'post',
            '/checkout/preferences',
            $payload,
            $order->id,
        );
        $checkoutUrl = $this->safeCheckoutUrl($remote['init_point'] ?? $remote['sandbox_init_point'] ?? null);
        abort_unless(! empty($remote['id']), 502, 'O Mercado Pago não retornou a intenção de compra.');

        DB::table('lookup_credit_purchases')->where('id', $order->id)->update([
            'provider_preference_id' => (string) $remote['id'],
            'checkout_url' => $checkoutUrl,
            'updated_at' => now(),
        ]);

        return $this->checkoutResponse(DB::table('lookup_credit_purchases')->where('id', $order->id)->firstOrFail());
    }

    public function history(int $tenant, Request $request): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $request->validate(['page' => 'sometimes|integer|min:1']);

        return DB::table('lookup_credit_purchases')
            ->where('tenant_id', $tenant)
            ->select([
                'id', 'product_code', 'product_name_snapshot', 'units',
                'unit_price_cents', 'amount_cents', 'currency', 'environment',
                'status', 'paid_at', 'refunded_cents', 'refunded_units',
                'refund_review_required', 'created_at',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(20);
    }

    public function usage(int $tenant, Request $request): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $request->validate(['page' => 'sometimes|integer|min:1']);

        return DB::table('lookup_requests as lookup')
            ->leftJoin('lookup_products as product', 'product.code', '=', 'lookup.product_code')
            ->where('lookup.tenant_id', $tenant)
            ->select([
                'lookup.id', 'lookup.product_code',
                DB::raw('COALESCE(product.name, lookup.product_code) as product_name'),
                'lookup.status', 'lookup.consumption_source', 'lookup.units',
                'lookup.created_at',
            ])
            ->orderByDesc('lookup.created_at')
            ->orderByDesc('lookup.id')
            ->paginate(20);
    }

    /**
     * Reconciles a direct Mercado Pago payment. Returns false when the
     * external payment is not one of our credit orders, allowing the existing
     * recurring subscription reconciliation to continue normally.
     */
    public function reconcilePayment(string $environment, string $paymentId): bool
    {
        if (! preg_match('/^[a-zA-Z0-9-]{1,180}$/D', $paymentId)) {
            return false;
        }

        $payment = MercadoSubscriptions::call($environment, 'get', '/v1/payments/'.rawurlencode($paymentId));
        $reference = $payment['external_reference'] ?? null;
        if (! is_string($reference) || ! Str::isUuid($reference)) {
            return false;
        }

        $order = DB::table('lookup_credit_purchases')
            ->where('id', $reference)
            ->where('environment', $environment)
            ->first();
        if (! $order) {
            return false;
        }

        $amount = (int) round(((float) ($payment['transaction_amount'] ?? 0)) * 100);
        $refunded = (int) round(((float) ($payment['transaction_amount_refunded'] ?? 0)) * 100);
        abort_unless(
            (string) ($payment['id'] ?? '') === $paymentId
                && ($payment['currency_id'] ?? null) === 'BRL'
                && $amount === (int) $order->amount_cents
                && ($payment['live_mode'] ?? null) === ($environment === 'production'),
            422,
            'Pagamento de créditos divergente; revisão necessária.',
        );
        abort_unless($refunded >= 0 && $refunded <= $amount, 422);

        DB::transaction(function () use ($environment, $payment, $paymentId, $order, $refunded): void {
            $locked = DB::table('lookup_credit_purchases')
                ->where('id', $order->id)
                ->where('environment', $environment)
                ->lockForUpdate()
                ->firstOrFail();
            if ($locked->provider_payment_id !== null && $locked->provider_payment_id !== $paymentId) {
                abort(409, 'Compra vinculada a outro pagamento; revisão necessária.');
            }

            $providerStatus = (string) ($payment['status'] ?? 'pending');
            $oldStatus = (string) $locked->status;
            $nextStatus = $oldStatus;
            if ($refunded > 0) {
                $nextStatus = 'refunded';
            } elseif ($providerStatus === 'approved') {
                abort_if($oldStatus === 'refunded', 409, 'Compra já estornada; revisão necessária.');
                $nextStatus = 'approved';
            } elseif (in_array($providerStatus, ['rejected', 'cancelled'], true) && $oldStatus === 'pending') {
                $nextStatus = $providerStatus;
            }

            $updates = [
                'provider_payment_id' => $paymentId,
                'status' => $nextStatus,
                'refunded_cents' => $refunded,
                'updated_at' => now(),
            ];
            if ($nextStatus === 'approved' && $locked->paid_at === null) {
                $updates['paid_at'] = now();
            }

            if ($nextStatus === 'approved') {
                $wallet = $this->lockedWallet((int) $locked->tenant_id);
                $alreadyCredited = DB::table('lookup_wallet_ledger')
                    ->where('purchase_id', $locked->id)
                    ->where('direction', 'credit')
                    ->where('source', 'credit_purchase')
                    ->exists();
                if (! $alreadyCredited) {
                    DB::table('tenant_lookup_wallets')->where('id', $wallet->id)->update([
                        'balance_units' => DB::raw('balance_units + '.(int) $locked->units),
                        'updated_at' => now(),
                    ]);
                    DB::table('lookup_wallet_ledger')->insert([
                        'tenant_id' => $locked->tenant_id,
                        'purchase_id' => $locked->id,
                        'actor_id' => $locked->actor_id,
                        'product_code' => $locked->product_code,
                        'direction' => 'credit',
                        'units' => $locked->units,
                        'source' => 'credit_purchase',
                        'reference' => $locked->id,
                        'metadata' => json_encode([
                            'amount_cents' => (int) $locked->amount_cents,
                            'provider_payment_id' => $paymentId,
                        ], JSON_THROW_ON_ERROR),
                        'created_at' => now(),
                    ]);
                }
            }

            if ($refunded > 0) {
                $targetUnits = min(
                    (int) $locked->units,
                    intdiv($refunded * (int) $locked->units, max(1, (int) $locked->amount_cents)),
                );
                $missing = max(0, $targetUnits - (int) $locked->refunded_units);
                $reversed = 0;
                if ($missing > 0) {
                    $wallet = $this->lockedWallet((int) $locked->tenant_id);
                    $available = max(0, (int) $wallet->balance_units - (int) $wallet->reserved_units);
                    $reversed = min($available, $missing);
                    if ($reversed > 0) {
                        DB::table('tenant_lookup_wallets')->where('id', $wallet->id)->update([
                            'balance_units' => DB::raw('balance_units - '.(int) $reversed),
                            'updated_at' => now(),
                        ]);
                        DB::table('lookup_wallet_ledger')->insert([
                            'tenant_id' => $locked->tenant_id,
                            'purchase_id' => $locked->id,
                            'actor_id' => $locked->actor_id,
                            'product_code' => $locked->product_code,
                            'direction' => 'debit',
                            'units' => $reversed,
                            'source' => 'credit_refund',
                            'reference' => $locked->id,
                            'metadata' => json_encode([
                                'refunded_cents' => $refunded,
                                'provider_payment_id' => $paymentId,
                            ], JSON_THROW_ON_ERROR),
                            'created_at' => now(),
                        ]);
                    }
                }
                $updates['refunded_units'] = (int) $locked->refunded_units + $reversed;
                $updates['refund_review_required'] = (int) $locked->refunded_units + $reversed < $targetUnits;
            }

            DB::table('lookup_credit_purchases')->where('id', $locked->id)->update($updates);
        }, 3);

        return true;
    }

    private function saleableProduct(string $code): object
    {
        $product = DB::table('lookup_products')
            ->where('code', $code)
            ->where('enabled', true)
            ->where('user_visible', true)
            ->first();
        abort_unless($product, 404, 'Serviço de consulta não encontrado.');
        $provider = $this->providers->provider((string) $product->provider_code);
        abort_unless($provider && $this->providers->available((string) $product->provider_code), 503, 'Este serviço está temporariamente indisponível.');
        if ($provider->balance_units !== null
            && (float) $provider->low_balance_units > 0
            && (float) $provider->balance_units <= (float) $provider->low_balance_units) {
            abort(503, 'Este serviço está temporariamente indisponível.');
        }
        abort_unless((int) $product->sale_price_cents > 0, 422, 'Este serviço ainda não possui preço de venda configurado.');

        return $product;
    }

    private function checkoutAvailable(User $actor, int $tenant): bool
    {
        return (bool) DB::table('saas_commercial_settings')->where('id', 1)->value('checkout_enabled')
            && $this->gateway($actor, $tenant, false) !== null;
    }

    private function gateway(User $actor, int $tenant, bool $required = true): ?object
    {
        $environments = WorkspaceBillingAuthority::webEnvironments($actor, $tenant);
        $gateway = DB::table('saas_gateways')
            ->where('active', true)
            ->whereNotNull('token')
            ->whereNotNull('secret')
            ->whereNotNull('return_url')
            ->whereIn('environment', $environments)
            ->first();
        if ($required) {
            abort_unless($gateway, 503, 'Mercado Pago não configurado.');
        }

        return $gateway;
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

    private function checkoutResponse(object $order): array
    {
        return [
            'id' => $order->id,
            'status' => $order->status,
            'checkout_url' => $order->checkout_url,
            'product_code' => $order->product_code,
            'units' => (int) $order->units,
            'amount_cents' => (int) $order->amount_cents,
        ];
    }

    private function safeCheckoutUrl(?string $url): string
    {
        abort_unless(is_string($url) && $url !== '', 502, 'O Mercado Pago não retornou um checkout seguro.');
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        abort_unless(
            ($parts['scheme'] ?? null) === 'https'
                && preg_match('/^(?:(?:www|sandbox)\.)?mercadopago\.com(?:\.br)?$/D', $host),
            502,
            'O Mercado Pago retornou um checkout inválido.',
        );

        return $url;
    }
}
