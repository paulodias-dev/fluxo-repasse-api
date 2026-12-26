<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lookup_credit_purchases', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('product_code', 60);
            $table->string('product_name_snapshot', 140);
            $table->unsignedInteger('units');
            $table->unsignedBigInteger('unit_price_cents');
            $table->unsignedBigInteger('amount_cents');
            $table->char('currency', 3)->default('BRL');
            $table->string('environment', 20);
            $table->string('status', 24)->default('pending');
            $table->string('provider_preference_id', 180)->nullable();
            $table->string('provider_payment_id', 180)->nullable();
            $table->unique(['environment', 'provider_payment_id']);
            $table->text('checkout_url')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->unsignedBigInteger('refunded_cents')->default(0);
            $table->unsignedInteger('refunded_units')->default(0);
            $table->boolean('refund_review_required')->default(false);
            $table->uuid('request_key')->nullable();
            $table->unique(['tenant_id', 'request_key'], 'lookup_credit_purchase_request_unique');
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'status', 'created_at']);
            $table->index(['tenant_id', 'product_code', 'created_at']);
        });

        Schema::table('lookup_wallet_ledger', function (Blueprint $table): void {
            $table->uuid('purchase_id')->nullable()->after('request_id');
            $table->foreign('purchase_id')
                ->references('id')
                ->on('lookup_credit_purchases')
                ->nullOnDelete();
            $table->index(['tenant_id', 'purchase_id']);
        });
    }

    public function down(): void
    {
        throw new LogicException('Preserve o histórico de compras e créditos veiculares.');
    }
};
