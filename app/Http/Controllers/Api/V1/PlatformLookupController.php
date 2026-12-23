<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\BillingAudit;
use App\Services\LookupCreditService;
use App\Services\LookupProviderRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class PlatformLookupController
{
    public function __construct(
        private readonly LookupCreditService $credits,
        private readonly LookupProviderRegistry $providers,
    ) {}

    public function config()
    {
        $providerRows = DB::table('lookup_providers')->orderBy('id')->get();
        $providerByCode = $providerRows->keyBy('code');
        $providers = $providerRows->map(fn (object $row): array => $this->provider($row))->values();
        $products = DB::table('lookup_products')->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn (object $row): array => $this->productPayload($row, $providerByCode->get($row->provider_code)))
            ->values();
        $plans = DB::table('saas_plans')->orderBy('id')->get(['id', 'name', 'monthly_cents', 'available']);
        $entitlements = DB::table('lookup_plan_entitlements')->orderBy('plan_id')->orderBy('product_code')->get();

        return response()->json([
            'providers' => $providers,
            'products' => $products,
            'plans' => $plans,
            'entitlements' => $entitlements,
            'metrics' => $this->lookupMetrics(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function updateProvider(Request $request, string $provider)
    {
        $reason = $this->confirm($request);
        $data = $request->validate([
            'base_url' => ['required', 'url:https', 'max:255'],
            'token' => ['sometimes', 'nullable', 'string', 'max:4096'],
            'clear_token' => ['sometimes', 'boolean'],
            'enabled' => ['required', 'boolean'],
            'low_balance_units' => ['required', 'numeric', 'min:0', 'max:999999999999.9999'],
        ]);

        return DB::transaction(function () use ($request, $provider, $data, $reason) {
            $row = DB::table('lookup_providers')->where('code', $provider)->lockForUpdate()->first();
            abort_unless($row, 404);
            $nextBaseUrl = rtrim($data['base_url'], '/');
            $newTokenProvided = array_key_exists('token', $data) && trim((string) ($data['token'] ?? '')) !== '';
            $tokenCleared = ($data['clear_token'] ?? false) === true;
            $connectionChanged = rtrim((string) $row->base_url, '/') !== $nextBaseUrl
                || $newTokenProvided
                || $tokenCleared
                || (bool) $row->enabled !== (bool) $data['enabled'];
            $update = [
                'base_url' => $nextBaseUrl,
                'enabled' => (bool) $data['enabled'],
                'low_balance_units' => $data['low_balance_units'],
                'updated_by' => $request->user('api')->id,
                'updated_at' => now(),
            ];
            if ($connectionChanged) {
                // O saldo só comprova a configuração atualmente salva. Qualquer
                // alteração de origem, credencial ou habilitação exige nova validação.
                $update['balance_units'] = null;
                $update['balance_checked_at'] = null;
            }
            if (($data['clear_token'] ?? false) === true) {
                $update['token_ciphertext'] = null;
            } elseif (array_key_exists('token', $data) && trim((string) $data['token']) !== '') {
                $update['token_ciphertext'] = Crypt::encryptString(trim((string) $data['token']));
            }
            DB::table('lookup_providers')->where('id', $row->id)->update($update);
            $after = DB::table('lookup_providers')->find($row->id);
            BillingAudit::record($request, 'lookup_provider_saved', 'lookup_provider', $provider,
                ['base_url' => $row->base_url, 'enabled' => (bool) $row->enabled, 'token_configured' => $row->token_ciphertext !== null, 'low_balance_units' => $row->low_balance_units],
                ['base_url' => $after->base_url, 'enabled' => (bool) $after->enabled, 'token_configured' => $after->token_ciphertext !== null, 'low_balance_units' => $after->low_balance_units], $reason);

            return response()->json(['data' => $this->provider($after)]);
        });
    }

    public function syncBalance(Request $request, string $provider)
    {
        $reason = $this->confirm($request);
        $row = DB::table('lookup_providers')->where('code', $provider)->first();
        abort_unless($row, 404);
        $balance = $this->providers->balance($provider);
        abort_unless($balance !== null, 502, 'Não foi possível consultar o saldo do provedor.');
        DB::table('lookup_providers')->where('id', $row->id)->update(['balance_units' => $balance, 'balance_checked_at' => now(), 'updated_at' => now()]);
        BillingAudit::record($request, 'lookup_provider_balance_synced', 'lookup_provider', $provider, null, ['balance_units' => $balance], $reason);

        return response()->json(['data' => $this->provider(DB::table('lookup_providers')->find($row->id))]);
    }

    public function updateProduct(Request $request, string $product)
    {
        $reason = $this->confirm($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:140'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'provider_code' => ['required', 'string', 'exists:lookup_providers,code'],
            'endpoint' => ['required', 'string', 'max:180', 'regex:/^(?:\{value\}|[A-Za-z0-9_\/-]+(?:\{value\})?)$/'],
            'enabled' => ['required', 'boolean'],
            'user_visible' => ['required', 'boolean'],
            'free_allowed' => ['required', 'boolean'],
            'charge_on_not_found' => ['required', 'boolean'],
            'provider_cost_cents' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999999999999'],
            'sale_price_cents' => ['required', 'integer', 'min:0', 'max:999999999999'],
            'cache_ttl_minutes' => ['required', 'integer', 'min:1', 'max:10080'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:9999'],
        ], [
            'endpoint.regex' => 'O endpoint deve ser {value} ou um caminho terminado em {value}.',
        ]);

        return DB::transaction(function () use ($request, $product, $data, $reason) {
            $row = DB::table('lookup_products')->where('code', $product)->lockForUpdate()->first();
            abort_unless($row, 404);
            $providerRow = DB::table('lookup_providers')->where('code', $data['provider_code'])->first();
            abort_unless($providerRow, 422, 'Selecione um provedor válido para o produto.');
            if ($product === 'plate_registration' && $data['provider_code'] === 'puxaplaca'
                && trim($data['endpoint'], '/') !== 'consulta/{value}') {
                abort(422, 'Para o PuxaPlaca, o cadastro por placa deve usar o endpoint /consulta/{value}.');
            }
            $providerCostCents = array_key_exists('provider_cost_cents', $data)
                ? $data['provider_cost_cents']
                : $row->provider_cost_cents;
            if ((bool) $data['enabled']) {
                abort_if(! (bool) $providerRow->enabled, 422, 'Ative o provedor antes de disponibilizar este produto.');
                abort_if($providerRow->token_ciphertext === null, 422, 'Configure o token do provedor antes de disponibilizar este produto.');
                abort_if($providerCostCents === null, 422, 'Informe o custo desta consulta antes de disponibilizar este produto.');
            }
            DB::table('lookup_products')->where('id', $row->id)->update([
                'name' => trim($data['name']),
                'description' => isset($data['description']) ? trim((string) $data['description']) ?: null : null,
                'provider_code' => $data['provider_code'],
                'endpoint' => '/'.ltrim($data['endpoint'], '/'),
                'enabled' => (bool) $data['enabled'],
                'user_visible' => (bool) $data['user_visible'],
                'free_allowed' => (bool) $data['free_allowed'],
                'charge_on_not_found' => (bool) $data['charge_on_not_found'],
                'provider_cost_cents' => $providerCostCents,
                'sale_price_cents' => (int) $data['sale_price_cents'],
                'cache_ttl_minutes' => (int) $data['cache_ttl_minutes'],
                'sort_order' => (int) $data['sort_order'],
                'updated_at' => now(),
            ]);
            $after = DB::table('lookup_products')->find($row->id);
            BillingAudit::record($request, 'lookup_product_saved', 'lookup_product', $product,
                $this->productAudit($row), $this->productAudit($after), $reason);

            return response()->json(['data' => $this->productPayload($after, $providerRow)]);
        });
    }

    public function updateEntitlement(Request $request, int $plan, string $product)
    {
        $reason = $this->confirm($request);
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'included_units' => ['required', 'integer', 'min:0', 'max:1000000'],
            'renewal_period' => ['required', 'in:lifetime,monthly'],
        ]);
        abort_unless(DB::table('saas_plans')->where('id', $plan)->exists(), 404);
        abort_unless(DB::table('lookup_products')->where('code', $product)->exists(), 404);
        $before = DB::table('lookup_plan_entitlements')->where('plan_id', $plan)->where('product_code', $product)->first();
        DB::table('lookup_plan_entitlements')->updateOrInsert(
            ['plan_id' => $plan, 'product_code' => $product],
            [...$data, 'updated_at' => now(), 'created_at' => $before?->created_at ?? now()]
        );
        $after = DB::table('lookup_plan_entitlements')->where('plan_id', $plan)->where('product_code', $product)->first();
        BillingAudit::record($request, 'lookup_entitlement_saved', 'lookup_entitlement', $plan.':'.$product,
            $before ? (array) $before : null, (array) $after, $reason);

        return response()->json(['data' => $after]);
    }

    public function wallet(int $tenant)
    {
        abort_unless(DB::table('tenants')->where('id', $tenant)->exists(), 404);

        return response()->json(['data' => $this->credits->overview($tenant)]);
    }

    public function grant(Request $request, int $tenant)
    {
        $reason = $this->confirm($request);
        $data = $request->validate(['units' => ['required', 'integer', 'min:1', 'max:1000000']]);
        abort_unless(DB::table('tenants')->where('id', $tenant)->exists(), 404);
        $result = $this->credits->grant($tenant, (int) $data['units'], (int) $request->user('api')->id, $reason);
        BillingAudit::record($request, 'lookup_wallet_granted', 'tenant', (string) $tenant, null, ['units' => (int) $data['units']], $reason);

        return response()->json(['data' => $result]);
    }

    public function metrics()
    {
        return response()->json(['data' => $this->lookupMetrics()]);
    }

    public function audit(Request $request)
    {
        $filters = $request->validate([
            'product_code' => ['sometimes', 'nullable', 'string', 'max:60'],
            'status' => ['sometimes', 'nullable', 'in:reserved,succeeded,not_found,failed'],
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
        ]);
        $query = DB::table('lookup_requests as request')
            ->leftJoin('lookup_products as product', 'product.code', '=', 'request.product_code')
            ->leftJoin('lookup_providers as provider', 'provider.code', '=', 'request.provider_code')
            ->select([
                'request.id',
                'request.created_at',
                'request.product_code',
                'product.name as product_name',
                'request.provider_code',
                'provider.name as provider_name',
                'request.status',
                'request.consumption_source',
                'request.units',
                'request.provider_cost_units',
                'request.provider_cost_cents',
                'request.sale_price_cents',
                'request.error_code',
                'request.error_message',
            ])
            ->when(filled($filters['product_code'] ?? null), fn ($q) => $q->where('request.product_code', $filters['product_code']))
            ->when(filled($filters['status'] ?? null), fn ($q) => $q->where('request.status', $filters['status']))
            ->when(filled($filters['from'] ?? null), fn ($q) => $q->whereDate('request.created_at', '>=', $filters['from']))
            ->when(filled($filters['to'] ?? null), fn ($q) => $q->whereDate('request.created_at', '<=', $filters['to']))
            ->orderByDesc('request.id');
        $page = $query->paginate(30)->through(function (object $row): array {
            $sale = (int) $row->sale_price_cents;
            $cost = $row->provider_cost_cents === null ? null : (int) $row->provider_cost_cents;

            return [
                'id' => (int) $row->id,
                'created_at' => $row->created_at,
                'product_code' => $row->product_code,
                'product_name' => $row->product_name,
                'provider_code' => $row->provider_code,
                'provider_name' => $row->provider_name,
                'status' => $row->status,
                'consumption_source' => $row->consumption_source,
                'units' => (int) $row->units,
                'provider_cost_units' => (string) $row->provider_cost_units,
                'provider_cost_cents' => $cost,
                'sale_price_cents' => $sale,
                'margin_cents' => $cost === null ? null : $sale - $cost,
                'margin_percent' => $sale > 0 && $cost !== null ? round((($sale - $cost) / $sale) * 100, 2) : null,
                'error_code' => $row->error_code,
                'error_message' => $row->error_message,
            ];
        });

        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    private function lookupMetrics(): array
    {
        $requests = DB::table('lookup_requests');
        $succeeded = (clone $requests)->where('status', 'succeeded');

        return [
            'total' => (int) (clone $requests)->count(),
            'succeeded' => (int) (clone $succeeded)->count(),
            'failed' => (int) (clone $requests)->whereIn('status', ['failed', 'not_found'])->count(),
            'free' => (int) (clone $succeeded)->where('consumption_source', 'included')->count(),
            'wallet' => (int) (clone $succeeded)->where('consumption_source', 'wallet')->count(),
            'provider_cost_units' => (string) ((clone $succeeded)->sum('provider_cost_units')),
            'revenue_cents' => (int) ((clone $succeeded)->sum('sale_price_cents')),
            'charged_revenue_cents' => (int) ((clone $succeeded)->where('consumption_source', 'wallet')->sum('sale_price_cents')),
            'provider_cost_cents' => (int) ((clone $succeeded)->sum('provider_cost_cents')),
            'cost_data_available' => (clone $succeeded)->whereNotNull('provider_cost_cents')->exists(),
            'cost_data_complete' => (clone $succeeded)->whereNull('provider_cost_cents')->doesntExist(),
        ];
    }

    private function provider(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'code' => $row->code,
            'name' => $row->name,
            'driver' => $row->driver,
            'base_url' => $row->base_url,
            'enabled' => (bool) $row->enabled,
            'token_configured' => $row->token_ciphertext !== null,
            'balance_units' => $row->balance_units === null ? null : (string) $row->balance_units,
            'low_balance_units' => (string) $row->low_balance_units,
            'balance_checked_at' => $row->balance_checked_at,
        ];
    }

    private function productPayload(object $row, ?object $provider = null): array
    {
        $providerCost = $row->provider_cost_cents === null ? null : (int) $row->provider_cost_cents;
        $sale = (int) $row->sale_price_cents;
        $margin = $providerCost === null ? null : $sale - $providerCost;

        return [
            'id' => (int) $row->id,
            'code' => $row->code,
            'name' => $row->name,
            'description' => $row->description,
            'provider_code' => $row->provider_code,
            'endpoint' => $row->endpoint,
            'enabled' => (bool) $row->enabled,
            'user_visible' => (bool) $row->user_visible,
            'free_allowed' => (bool) $row->free_allowed,
            'charge_on_not_found' => (bool) $row->charge_on_not_found,
            'provider_cost_units' => (string) $row->provider_cost_units,
            'provider_cost_cents' => $providerCost,
            'sale_price_cents' => $sale,
            'margin_cents' => $margin,
            'margin_percent' => $sale > 0 && $margin !== null ? round(($margin / $sale) * 100, 2) : null,
            'markup_percent' => $providerCost > 0 && $margin !== null ? round(($margin / $providerCost) * 100, 2) : null,
            'cache_ttl_minutes' => (int) $row->cache_ttl_minutes,
            'sort_order' => (int) $row->sort_order,
        ];
    }

    private function productAudit(object $row): array
    {
        return collect((array) $row)->except(['created_at', 'updated_at'])->all();
    }

    private function confirm(Request $request): string
    {
        $data = $request->validate([
            // Kept as optional compatibility fields for older admin builds. New builds
            // rely on the authenticated platform role and scope policy.
            'password' => ['sometimes', 'nullable', 'string', 'max:1024'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        if (filled($data['password'] ?? null)) {
            abort_unless(Hash::check($data['password'], $request->user('api')->password), 403, 'Confirmação de senha inválida.');
        }

        $reason = trim((string) ($data['reason'] ?? ''));
        return $reason !== '' ? $reason : 'Alteração de consultas pelo administrador autenticado.';
    }
}
