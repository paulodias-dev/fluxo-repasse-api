<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Services\LookupCreditService;
use App\Services\LookupProviderRegistry;
use App\Support\TenantRoles;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class VehicleLookupCreditsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminUserSeeder::class);
        Cache::flush();
    }

    public function test_plate_lookup_consumes_included_quota_once_and_then_uses_cache(): void
    {
        [$tenant, $token] = $this->actor('lookup-free');
        $this->enableProduct($tenant->id, 'plate_registration', 1);
        DB::table('lookup_providers')->where('code', 'placaefipe')->update([
            'token_ciphertext' => Crypt::encryptString('provider-token'),
            'enabled' => true,
        ]);
        Http::fake(fn () => Http::response([
            'placa' => 'ABC1234',
            'marca' => 'VW',
            'modelo' => 'POLO',
            'versao' => 'POLO 1.0',
            'ano_modelo' => 2023,
            'fipe' => [
                'codigo' => '005123-4',
                'valor' => 98000,
                'referencia' => 'dezembro de 2026',
                'versoes' => [],
            ],
        ]));

        $first = $this->withToken($token)->getJson('/api/v1/vehicle-lookup/plate?plate=ABC1234')
            ->assertOk()->assertJsonPath('data.status', 'matched')
            ->assertJsonPath('data.consumption.source', 'included');
        $first->assertJsonPath('data.consumption.included_remaining', 0);

        $this->withToken($token)->getJson('/api/v1/vehicle-lookup/plate?plate=ABC1234')
            ->assertOk()->assertJsonPath('data.status', 'matched')
            ->assertJsonPath('data.consumption.source', 'cache');

        Http::assertSentCount(1);
        $this->assertDatabaseHas('lookup_requests', [
            'tenant_id' => $tenant->id,
            'product_code' => 'plate_registration',
            'status' => 'succeeded',
            'consumption_source' => 'included',
        ]);
    }

    public function test_plate_lookup_requires_credit_after_included_quota_is_exhausted(): void
    {
        [$tenant, $token] = $this->actor('lookup-no-credit');
        $this->enableProduct($tenant->id, 'plate_registration', 0);
        DB::table('lookup_providers')->where('code', 'placaefipe')->update([
            'token_ciphertext' => Crypt::encryptString('provider-token'),
            'enabled' => true,
        ]);
        Http::fake();

        $this->withToken($token)->getJson('/api/v1/vehicle-lookup/plate?plate=ABC1234')
            ->assertOk()->assertJsonPath('data.status', 'credit_required');
        Http::assertNothingSent();
    }

    public function test_placafipe_lookup_uses_documented_post_contract_and_normalizes_response(): void
    {
        [$tenant, $token] = $this->actor('lookup-placafipe-contract');
        $this->enableProduct($tenant->id, 'plate_registration', 1);
        DB::table('lookup_providers')->where('code', 'placaefipe')->update([
            'token_ciphertext' => Crypt::encryptString('provider-token'),
            'enabled' => true,
            'base_url' => 'https://api.placaefipe.com.br/v1/placas',
        ]);
        Http::fake([
            'https://api.placafipe.com.br/getplacafipe' => Http::response([
                'codigo' => 1,
                'msg' => 'total de 1 modelo encontrado',
                'placa' => 'ABC1234',
                'fipe' => [[
                    'codigo_fipe' => '005123-4',
                    'valor' => '98000.00',
                    'mes_referencia' => 'dezembro de 2026',
                    'modelo' => 'POLO 1.0',
                ]],
                'informacoes_veiculo' => [
                    'marca' => 'VW',
                    'modelo' => 'POLO',
                    'ano_modelo' => '2023',
                ],
            ]),
        ]);

        $this->withToken($token)->getJson('/api/v1/vehicle-lookup/plate?plate=ABC1234')
            ->assertOk()
            ->assertJsonPath('data.status', 'matched')
            ->assertJsonPath('data.vehicle.brand', 'VW')
            ->assertJsonPath('data.vehicle.model', 'POLO');

        Http::assertSent(function ($request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.placafipe.com.br/getplacafipe'
                && $request->data() === [
                    'placa' => 'ABC1234',
                    'token' => 'provider-token',
                ];
        });
    }

    public function test_placafipe_balance_uses_getquotas_and_returns_remaining_daily_units(): void
    {
        DB::table('lookup_providers')->where('code', 'placaefipe')->update([
            'token_ciphertext' => Crypt::encryptString('provider-token'),
            'enabled' => true,
            'base_url' => 'https://api.placaefipe.com.br/v1/placas',
        ]);
        Http::fake([
            'https://api.placafipe.com.br/getquotas' => Http::response([
                'codigo' => 1,
                'msg' => 'Uso diário: 10 consultas',
                'limite_diario' => 185,
                'uso_diario' => '10',
            ]),
        ]);

        $this->assertSame('175', app(LookupProviderRegistry::class)->balance('placaefipe'));

        Http::assertSent(function ($request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.placafipe.com.br/getquotas'
                && $request->data() === ['token' => 'provider-token'];
        });
    }

    public function test_plate_request_key_is_idempotent_even_after_cache_is_cleared(): void
    {
        [$tenant, $token] = $this->actor('lookup-idempotent');
        $this->enableProduct($tenant->id, 'plate_registration', 1);
        DB::table('lookup_providers')->where('code', 'placaefipe')->update([
            'token_ciphertext' => Crypt::encryptString('provider-token'),
            'enabled' => true,
        ]);
        Http::fake(fn () => Http::response([
            'marca' => 'VW', 'modelo' => 'GOL', 'versao' => '1.0', 'ano_modelo' => 2020,
        ]));
        $key = (string) Str::uuid();

        $this->withToken($token)->getJson('/api/v1/vehicle-lookup/plate?plate=ABC1234&request_key='.$key)
            ->assertOk()->assertJsonPath('data.status', 'matched');
        Cache::flush();
        $this->withToken($token)->getJson('/api/v1/vehicle-lookup/plate?plate=ABC1234&request_key='.$key)
            ->assertOk()->assertJsonPath('data.status', 'matched');

        Http::assertSentCount(1);
        $this->assertDatabaseCount('lookup_requests', 1);
    }

    public function test_lookup_is_persisted_refresh_is_explicit_and_history_keeps_each_version(): void
    {
        [$tenant, $token] = $this->actor('lookup-history');
        $this->enableProduct($tenant->id, 'plate_registration', 1);
        DB::table('lookup_providers')->where('code', 'placaefipe')->update([
            'token_ciphertext' => Crypt::encryptString('provider-token'),
            'enabled' => true,
        ]);
        Http::fake([
            '*' => Http::sequence()
                ->push([
                    'placa' => 'ABC1234',
                    'marca' => 'VW',
                    'modelo' => 'GOL',
                    'versao' => '1.0',
                    'ano_modelo' => 2020,
                ])
                ->push([
                    'placa' => 'ABC1234',
                    'marca' => 'VW',
                    'modelo' => 'POLO',
                    'versao' => '1.0',
                    'ano_modelo' => 2023,
                ]),
        ]);

        $this->withToken($token)->getJson('/api/v1/vehicle-lookup/plate?plate=ABC1234')
            ->assertOk()
            ->assertJsonPath('data.status', 'matched')
            ->assertJsonPath('data.vehicle.model', 'GOL')
            ->assertJsonPath('data.lookup.from_storage', false)
            ->assertJsonPath('data.lookup.history_count', 1);

        // O último resultado deve continuar disponível mesmo se a consulta e o
        // provedor forem desabilitados depois da consulta original.
        DB::table('lookup_products')->where('code', 'plate_registration')->update(['enabled' => false]);
        DB::table('lookup_providers')->where('code', 'placaefipe')->update(['enabled' => false]);
        Cache::flush();
        $this->withToken($token)->getJson('/api/v1/vehicle-lookup/plate?plate=ABC1234')
            ->assertOk()
            ->assertJsonPath('data.status', 'matched')
            ->assertJsonPath('data.vehicle.model', 'GOL')
            ->assertJsonPath('data.lookup.from_storage', true)
            ->assertJsonPath('data.lookup.history_count', 1)
            ->assertJsonPath('data.consumption.charged', false);

        $this->assertDatabaseCount('vehicle_lookup_snapshots', 1);
        Http::assertSentCount(1);

        DB::table('lookup_products')->where('code', 'plate_registration')->update(['enabled' => true]);
        DB::table('lookup_providers')->where('code', 'placaefipe')->update(['enabled' => true]);

        app(LookupCreditService::class)->grant(
            $tenant->id,
            1,
            (int) DB::table('users')->where('tenant_id', $tenant->id)->value('id'),
            'Crédito para atualizar histórico',
        );

        $this->withToken($token)->getJson('/api/v1/vehicle-lookup/plate?plate=ABC1234&refresh=1')
            ->assertOk()
            ->assertJsonPath('data.status', 'matched')
            ->assertJsonPath('data.vehicle.model', 'POLO')
            ->assertJsonPath('data.lookup.from_storage', false)
            ->assertJsonPath('data.lookup.history_count', 2)
            ->assertJsonPath('data.consumption.charged', true);

        $history = $this->withToken($token)
            ->getJson('/api/v1/vehicle-lookup/history/plate_registration?value=ABC1234')
            ->assertOk()
            ->assertJsonPath('data.status', 'ok');

        $history->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.current', true)
            ->assertJsonPath('data.items.0.payload.modelo', 'POLO')
            ->assertJsonPath('data.items.1.current', false)
            ->assertJsonPath('data.items.1.payload.modelo', 'GOL');

        $this->assertDatabaseCount('vehicle_lookup_snapshots', 2);
        $this->assertDatabaseCount('lookup_requests', 2);
        Http::assertSentCount(2);
    }

    public function test_legacy_cache_hit_is_materialized_as_a_permanent_snapshot(): void
    {
        [$tenant, $token] = $this->actor('lookup-cache-materialization');
        $this->enableProduct($tenant->id, 'plate_registration', 0);
        DB::table('lookup_providers')->where('code', 'placaefipe')->update([
            'token_ciphertext' => Crypt::encryptString('provider-token'),
            'enabled' => true,
        ]);
        $payload = [
            'placa' => 'ABC1234',
            'marca' => 'VW',
            'modelo' => 'GOL',
            'motor' => 'ABC987',
            'renavam' => '123456789',
        ];
        $hash = hash('sha256', 'plate_registration|ABC1234');
        Cache::put('lookup:v1:'.$tenant->id.':plate_registration:'.$hash, [
            'status' => 'matched',
            'payload' => $payload,
        ]);
        Http::fake();

        $this->withToken($token)->getJson('/api/v1/vehicle-lookup/plate?plate=ABC1234')
            ->assertOk()
            ->assertJsonPath('data.status', 'matched')
            ->assertJsonPath('data.lookup.from_storage', true)
            ->assertJsonPath('data.lookup.history_count', 1);

        $this->assertDatabaseHas('vehicle_lookup_snapshots', [
            'tenant_id' => $tenant->id,
            'product_code' => 'plate_registration',
            'normalized_input' => 'ABC1234',
        ]);
        Http::assertNothingSent();
    }

    public function test_not_found_lookup_is_persisted_and_not_retried_without_refresh(): void
    {
        [$tenant, $token] = $this->actor('lookup-not-found-history');
        $this->enableProduct($tenant->id, 'plate_registration', 1);
        DB::table('lookup_providers')->where('code', 'placaefipe')->update([
            'token_ciphertext' => Crypt::encryptString('provider-token'),
            'enabled' => true,
        ]);
        Http::fake(fn () => Http::response([
            'codigo' => 759,
            'msg' => 'Placa não encontrada',
        ]));

        $this->withToken($token)->getJson('/api/v1/vehicle-lookup/plate?plate=ABC1234')
            ->assertOk()
            ->assertJsonPath('data.status', 'not_found')
            ->assertJsonPath('data.lookup.status', 'not_found')
            ->assertJsonPath('data.lookup.from_storage', false);

        DB::table('lookup_products')->where('code', 'plate_registration')->update(['enabled' => false]);
        DB::table('lookup_providers')->where('code', 'placaefipe')->update(['enabled' => false]);

        $this->withToken($token)->getJson('/api/v1/vehicle-lookup/plate?plate=ABC1234')
            ->assertOk()
            ->assertJsonPath('data.status', 'not_found')
            ->assertJsonPath('data.lookup.status', 'not_found')
            ->assertJsonPath('data.lookup.from_storage', true);

        $this->assertDatabaseHas('vehicle_lookup_snapshots', [
            'tenant_id' => $tenant->id,
            'product_code' => 'plate_registration',
            'status' => 'not_found',
        ]);
        Http::assertSentCount(1);
    }

    public function test_provider_http_404_is_configuration_error_and_can_be_retried(): void
    {
        [$tenant, $token] = $this->actor('lookup-provider-404');
        $this->enableProduct($tenant->id, 'plate_registration', 1);
        DB::table('lookup_providers')->where('code', 'placaefipe')->update([
            'token_ciphertext' => Crypt::encryptString('provider-token'),
            'enabled' => true,
        ]);
        Http::fake([
            '*' => Http::sequence()
                ->push([], 404)
                ->push([
                    'codigo' => 1,
                    'informacoes_veiculo' => [
                        'marca' => 'VW',
                        'modelo' => 'GOL',
                        'ano_modelo' => '2020',
                    ],
                ]),
        ]);

        $this->withToken($token)->getJson('/api/v1/vehicle-lookup/plate?plate=ABC1234')
            ->assertOk()
            ->assertJsonPath('data.status', 'unavailable')
            ->assertJsonPath('data.consumption.charged', false)
            ->assertJsonPath('data.message', 'O endpoint de consultas do provedor não foi encontrado. Revise a URL configurada no administrador.');

        $this->assertDatabaseCount('vehicle_lookup_snapshots', 0);

        $this->withToken($token)->getJson('/api/v1/vehicle-lookup/plate?plate=ABC1234')
            ->assertOk()
            ->assertJsonPath('data.status', 'matched')
            ->assertJsonPath('data.vehicle.model', 'GOL');

        Http::assertSentCount(2);
    }

    public function test_paid_chassis_lookup_uses_wallet_credit_and_puxa_header(): void
    {
        [$tenant, $token] = $this->actor('lookup-paid');
        DB::table('lookup_products')->where('code', 'chassis')->update(['enabled' => true]);
        DB::table('lookup_providers')->where('code', 'puxaplaca')->update([
            'token_ciphertext' => Crypt::encryptString('puxa-token'),
            'enabled' => true,
            'base_url' => 'https://api.puxaplaca.app/v2',
        ]);
        app(LookupCreditService::class)->grant($tenant->id, 1, 1, 'Crédito de teste');
        Http::fake(fn ($request) => Http::response([
            'chassi' => ['marca' => 'VW', 'modelo' => 'GOL', 'anoModelo' => 2020],
            'message' => 'Chassi consultado com sucesso',
            'error' => false,
        ]));

        $this->withToken($token)->getJson('/api/v1/vehicle-lookup/paid/chassis?value=9BWZZZ30ZKT089807')
            ->assertOk()->assertJsonPath('data.status', 'matched')
            ->assertJsonPath('data.consumption.source', 'wallet');

        Http::assertSent(function ($request): bool {
            return $request->hasHeader('token', 'puxa-token')
                && str_ends_with($request->url(), '/consulta_chassi/9BWZZZ30ZKT089807');
        });
        $this->assertDatabaseHas('tenant_lookup_wallets', ['tenant_id' => $tenant->id, 'balance_units' => 0]);
        $this->assertDatabaseHas('lookup_wallet_ledger', [
            'tenant_id' => $tenant->id,
            'direction' => 'debit',
            'source' => 'lookup_consumption',
        ]);
    }

    private function enableProduct(int $tenant, string $product, int $included): void
    {
        DB::table('tenants')->where('id', $tenant)->update(['saas_managed' => true]);
        $plan = DB::table('saas_plans')->where('default_free', true)->firstOrFail();
        DB::table('lookup_products')->where('code', $product)->update(['enabled' => true]);
        DB::table('lookup_plan_entitlements')->updateOrInsert(
            ['plan_id' => $plan->id, 'product_code' => $product],
            ['enabled' => true, 'included_units' => $included, 'renewal_period' => 'lifetime',
                'created_at' => now(), 'updated_at' => now()]
        );
    }

    private function actor(string $slug): array
    {
        $tenant = Tenant::create(['name' => $slug, 'slug' => $slug, 'is_active' => true]);
        $user = User::create([
            'tenant_id' => $tenant->id,
            'name' => 'Admin '.$slug,
            'email' => $slug.'@example.invalid',
            'password' => 'Senha&Aleatoria12345',
            'email_verified_at' => now(),
        ]);
        $roles = TenantRoles::provision((int) $tenant->id);
        $user->roles()->sync([$roles['tenant_admin']->id]);

        return [$tenant, auth('api')->login($user)];
    }
}
