<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Services\LookupCreditService;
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
