<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantRoles;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class LookupCreditPurchaseTest extends TestCase
{
    use RefreshDatabase;

    private function company(): Tenant
    {
        $this->seed(AdminUserSeeder::class);
        $tenant = Tenant::create(['name' => 'Consultas QA', 'slug' => 'lookup-credit-test', 'is_active' => true]);
        $user = User::create([
            'tenant_id' => $tenant->id,
            'name' => 'Admin Consultas',
            'email' => 'lookup-admin@example.invalid',
            'password' => 'Senha&Aleatoria12345',
            'email_verified_at' => now(),
        ]);
        $roles = TenantRoles::provision($tenant->id);
        $user->roles()->sync([$roles['tenant_admin']->id]);
        $this->withToken(auth('api')->login($user));

        DB::table('lookup_providers')->where('code', 'placaefipe')->update([
            'enabled' => true,
            'token_ciphertext' => Crypt::encryptString('provider-token'),
        ]);
        DB::table('lookup_products')->where('code', 'plate_registration')->update([
            'enabled' => true,
            'sale_price_cents' => 990,
        ]);
        DB::table('saas_gateways')->where('environment', 'production')->update([
            'active' => true,
            'token' => Crypt::encryptString('mercado-token'),
            'secret' => Crypt::encryptString('webhook-secret'),
            'return_url' => 'https://example.invalid/billing/return',
        ]);

        return $tenant;
    }

    public function test_credit_checkout_is_idempotent_and_only_approved_payment_credits_wallet(): void
    {
        $tenant = $this->company();
        $requestKey = (string) Str::uuid();
        Http::fake([
            '*/checkout/preferences' => function ($request): mixed {
                $this->assertNotEmpty($request['external_reference']);
                $this->assertSame(3, $request['items'][0]['quantity']);
                $this->assertSame(9.90, $request['items'][0]['unit_price']);

                return Http::response([
                    'id' => 'preference-credit-1',
                    'init_point' => 'https://www.mercadopago.com.br/checkout/credits',
                ]);
            },
        ]);
        $payload = [
            'product_code' => 'plate_registration',
            'units' => 3,
            'request_key' => $requestKey,
            'expected_unit_price_cents' => 990,
        ];

        $first = $this->postJson('/api/v1/billing/credits/checkout', $payload)
            ->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('units', 3)
            ->json();
        $this->postJson('/api/v1/billing/credits/checkout', $payload)
            ->assertOk()
            ->assertJsonPath('id', $first['id']);
        $this->assertDatabaseCount('lookup_credit_purchases', 1);

        Http::fake([
            '*/authorized_payments/search*' => Http::response(['results' => []]),
            '*/v1/payments/payment-credit-1' => Http::response([
                'id' => 'payment-credit-1',
                'external_reference' => $first['id'],
                'currency_id' => 'BRL',
                'live_mode' => true,
                'status' => 'approved',
                'transaction_amount' => 29.70,
                'transaction_amount_refunded' => 0,
            ]),
        ]);
        $ts = (string) time();
        $signature = hash_hmac('sha256', "id:payment-credit-1;request-id:credit-test;ts:{$ts};", 'webhook-secret');
        $headers = [
            'x-request-id' => 'credit-test',
            'x-signature' => "ts={$ts},v1={$signature}",
        ];
        $webhook = '/api/v1/billing/notifications/production?data.id=payment-credit-1';
        $this->postJson($webhook, ['type' => 'payment'], $headers)->assertNoContent();
        $this->postJson($webhook, ['type' => 'payment'], $headers)->assertNoContent();

        $this->assertDatabaseHas('lookup_credit_purchases', [
            'id' => $first['id'],
            'status' => 'approved',
            'provider_payment_id' => 'payment-credit-1',
        ]);
        $this->assertDatabaseHas('tenant_lookup_wallets', ['tenant_id' => $tenant->id, 'balance_units' => 3]);
        $this->assertDatabaseCount('lookup_wallet_ledger', 1);
        $this->getJson('/api/v1/billing/credits/history')
            ->assertOk()
            ->assertJsonPath('data.0.id', $first['id'])
            ->assertJsonPath('data.0.amount_cents', 2970);
    }

    public function test_credit_checkout_rejects_stale_price_and_non_admin_cannot_create_order(): void
    {
        $tenant = $this->company();
        $this->postJson('/api/v1/billing/credits/checkout', [
            'product_code' => 'plate_registration',
            'units' => 1,
            'request_key' => (string) Str::uuid(),
            'expected_unit_price_cents' => 991,
        ])->assertConflict();

        $user = User::create([
            'tenant_id' => $tenant->id,
            'name' => 'Operador Consultas',
            'email' => 'lookup-user@example.invalid',
            'password' => 'Senha&Aleatoria12345',
            'email_verified_at' => now(),
        ]);
        $roles = TenantRoles::provision($tenant->id);
        $user->roles()->sync([$roles['tenant_user']->id]);
        $this->withToken(auth('api')->login($user));
        $this->postJson('/api/v1/billing/credits/checkout', [
            'product_code' => 'plate_registration',
            'units' => 1,
            'request_key' => (string) Str::uuid(),
            'expected_unit_price_cents' => 990,
        ])->assertForbidden();
    }
}
