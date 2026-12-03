<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void {
        Schema::table('saas_plans',function(Blueprint $t){
            $t->unsignedBigInteger('annual_cents')->nullable();
            $t->string('apple_monthly_sku',120)->nullable()->unique();
            $t->string('apple_annual_sku',120)->nullable()->unique();
            $t->string('google_monthly_sku',120)->nullable()->unique();
            $t->string('google_annual_sku',120)->nullable()->unique();
            $t->string('google_monthly_base_plan',100)->nullable();
            $t->string('google_annual_base_plan',100)->nullable();
        });
        Schema::table('tenants',function(Blueprint $t){
            $t->uuid('store_account_token')->nullable()->unique();
            $t->timestamp('store_checkout_until')->nullable();
            $t->string('store_checkout_channel',24)->nullable();
        });
        Schema::table('saas_subscriptions',function(Blueprint $t){
            $t->string('billing_period',12)->default('monthly');
            $t->unsignedBigInteger('contract_cents')->nullable();
            $t->string('channel',24)->default('mercado_pago');
            $t->string('store_product_id',120)->nullable();
            $t->string('store_base_plan',100)->nullable();
            $t->text('store_reference_ciphertext')->nullable();
            $t->timestamp('store_verified_at')->nullable();
        });
        DB::table('saas_subscriptions')->whereNull('contract_cents')->update(['contract_cents'=>DB::raw('monthly_cents')]);
    }
    public function down(): void { throw new \LogicException('Preserve o histórico de contratos e periodicidades.'); }
};
