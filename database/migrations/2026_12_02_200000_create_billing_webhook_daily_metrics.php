<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_webhook_daily_metrics', function (Blueprint $table) {
            $table->date('day');
            $table->string('environment', 16);
            $table->string('kind', 40);
            $table->string('outcome', 12);
            $table->unsignedBigInteger('deliveries')->default(0);
            $table->timestamp('last_seen_at')->nullable();
            $table->primary(['day', 'environment', 'kind', 'outcome'], 'billing_webhook_daily_pk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_webhook_daily_metrics');
    }
};
