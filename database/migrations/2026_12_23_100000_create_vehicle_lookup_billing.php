<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lookup_providers', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->string('driver', 40);
            $table->string('base_url', 255);
            $table->text('token_ciphertext')->nullable();
            $table->boolean('enabled')->default(false);
            $table->decimal('balance_units', 19, 4)->nullable();
            $table->decimal('low_balance_units', 19, 4)->default(0);
            $table->timestamp('balance_checked_at')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('lookup_products', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 60)->unique();
            $table->string('name', 140);
            $table->text('description')->nullable();
            $table->string('provider_code', 40);
            $table->string('endpoint', 180);
            $table->boolean('enabled')->default(false);
            $table->boolean('user_visible')->default(true);
            $table->boolean('free_allowed')->default(false);
            $table->boolean('charge_on_not_found')->default(false);
            $table->decimal('provider_cost_units', 19, 4)->default(0);
            $table->unsignedBigInteger('sale_price_cents')->default(0);
            $table->unsignedInteger('cache_ttl_minutes')->default(360);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['enabled', 'user_visible']);
        });

        Schema::create('lookup_plan_entitlements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('plan_id')->constrained('saas_plans')->cascadeOnDelete();
            $table->string('product_code', 60);
            $table->boolean('enabled')->default(false);
            $table->unsignedInteger('included_units')->default(0);
            $table->string('renewal_period', 16)->default('lifetime');
            $table->timestamps();
            $table->unique(['plan_id', 'product_code']);
            $table->index(['product_code', 'enabled']);
        });

        Schema::create('tenant_lookup_wallets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained('tenants')->cascadeOnDelete();
            $table->unsignedBigInteger('balance_units')->default(0);
            $table->unsignedBigInteger('reserved_units')->default(0);
            $table->timestamps();
        });

        Schema::create('lookup_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('product_code', 60);
            $table->string('provider_code', 40)->nullable();
            $table->string('normalized_input', 180);
            $table->char('input_hash', 64);
            $table->uuid('request_key')->nullable();
            $table->string('status', 20)->default('reserved');
            $table->string('consumption_source', 20)->nullable();
            $table->string('period_key', 16)->nullable();
            $table->unsignedInteger('units')->default(1);
            $table->decimal('provider_cost_units', 19, 4)->default(0);
            $table->unsignedBigInteger('sale_price_cents')->default(0);
            $table->string('provider_request_id', 180)->nullable();
            $table->char('response_hash', 64)->nullable();
            $table->json('response_summary')->nullable();
            $table->string('error_code', 60)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'product_code', 'input_hash']);
            $table->index(['tenant_id', 'product_code', 'status', 'period_key']);
            $table->index(['status', 'created_at']);
            $table->unique(['tenant_id', 'request_key']);
        });

        Schema::create('lookup_wallet_ledger', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('request_id')->nullable()->constrained('lookup_requests')->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('product_code', 60)->nullable();
            $table->string('direction', 16);
            $table->unsignedBigInteger('units');
            $table->string('source', 32);
            $table->string('reference', 120)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at');
            $table->index(['tenant_id', 'created_at']);
            $table->index(['tenant_id', 'product_code', 'direction']);
        });

        DB::table('lookup_providers')->insertOrIgnore([
            [
                'code' => 'placaefipe',
                'name' => 'Placa e FIPE',
                'driver' => 'legacy_placaefipe',
                'base_url' => 'https://api.placaefipe.com.br/v1/placas',
                'enabled' => true,
                'low_balance_units' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'code' => 'puxaplaca',
                'name' => 'PuxaPlaca',
                'driver' => 'puxaplaca',
                'base_url' => 'https://api.puxaplaca.app/v2',
                'enabled' => false,
                'low_balance_units' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('lookup_products')->insertOrIgnore([
            [
                'code' => 'plate_registration',
                'name' => 'Cadastro por placa',
                'description' => 'Preenche os dados básicos do veículo durante o cadastro.',
                'provider_code' => 'placaefipe',
                'endpoint' => '{value}',
                'enabled' => false,
                'user_visible' => true,
                'free_allowed' => true,
                'charge_on_not_found' => false,
                'provider_cost_units' => 0,
                'sale_price_cents' => 0,
                'cache_ttl_minutes' => 360,
                'sort_order' => 10,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'code' => 'chassis',
                'name' => 'Consulta por chassi',
                'description' => 'Consulta detalhada a partir do número do chassi.',
                'provider_code' => 'puxaplaca',
                'endpoint' => '/consulta_chassi/{value}',
                'enabled' => false,
                'user_visible' => true,
                'free_allowed' => false,
                'charge_on_not_found' => false,
                'provider_cost_units' => 0,
                'sale_price_cents' => 0,
                'cache_ttl_minutes' => 1440,
                'sort_order' => 20,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'code' => 'motor',
                'name' => 'Consulta por motor',
                'description' => 'Consulta detalhada a partir do número do motor.',
                'provider_code' => 'puxaplaca',
                'endpoint' => '/consulta_motor/{value}',
                'enabled' => false,
                'user_visible' => true,
                'free_allowed' => false,
                'charge_on_not_found' => false,
                'provider_cost_units' => 0,
                'sale_price_cents' => 0,
                'cache_ttl_minutes' => 1440,
                'sort_order' => 30,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'code' => 'recall',
                'name' => 'Consulta de recall',
                'description' => 'Verifica campanhas de recall vinculadas ao chassi.',
                'provider_code' => 'puxaplaca',
                'endpoint' => '/recall/{value}',
                'enabled' => false,
                'user_visible' => true,
                'free_allowed' => false,
                'charge_on_not_found' => false,
                'provider_cost_units' => 0,
                'sale_price_cents' => 0,
                'cache_ttl_minutes' => 1440,
                'sort_order' => 40,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'code' => 'auction_history',
                'name' => 'Histórico de leilão',
                'description' => 'Produto reservado para o provedor de histórico de leilão.',
                'provider_code' => 'puxaplaca',
                'endpoint' => '/historico_leilao/{value}',
                'enabled' => false,
                'user_visible' => true,
                'free_allowed' => false,
                'charge_on_not_found' => false,
                'provider_cost_units' => 0,
                'sale_price_cents' => 0,
                'cache_ttl_minutes' => 1440,
                'sort_order' => 50,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $productCodes = DB::table('lookup_products')->pluck('code');
        foreach (DB::table('saas_plans')->pluck('id') as $planId) {
            foreach ($productCodes as $productCode) {
                DB::table('lookup_plan_entitlements')->insertOrIgnore([
                    'plan_id' => $planId,
                    'product_code' => $productCode,
                    'enabled' => false,
                    'included_units' => 0,
                    'renewal_period' => 'lifetime',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        throw new LogicException('Preserve o histórico de consultas, créditos e custos.');
    }
};
