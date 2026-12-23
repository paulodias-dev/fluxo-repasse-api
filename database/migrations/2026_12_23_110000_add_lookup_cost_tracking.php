<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lookup_providers', function (Blueprint $table): void {
            $table->unsignedBigInteger('unit_cost_cents')->nullable();
        });

        Schema::table('lookup_requests', function (Blueprint $table): void {
            $table->unsignedBigInteger('provider_unit_cost_cents')->nullable();
            $table->unsignedBigInteger('provider_cost_cents')->nullable();
        });
    }

    public function down(): void
    {
        throw new LogicException('Preserve o histórico de custos das consultas veiculares.');
    }
};
