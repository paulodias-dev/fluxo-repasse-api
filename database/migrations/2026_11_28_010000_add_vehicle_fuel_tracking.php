<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repasse_cases', function (Blueprint $table): void {
            $table->unsignedInteger('odometer_at_purchase_km')->nullable();
            $table->string('fuel_type', 20)->nullable();
        });

        Schema::create('repasse_case_fuel_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('repasse_case_id')->constrained('repasse_cases')->restrictOnDelete();
            $table->foreignId('financial_entry_id')->unique()
                ->constrained('repasse_case_financial_entries')->restrictOnDelete();
            $table->unsignedInteger('odometer_km');
            // Integer millilitres: 1.250 L = 1250 mL, never floating point.
            $table->unsignedInteger('volume_ml');
            $table->boolean('full_tank');
            $table->uuid('request_key');
            $table->char('intent_sha256', 64);
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'request_key'], 'fuel_tenant_request_unique');
            $table->index(['tenant_id', 'repasse_case_id', 'id'], 'fuel_tenant_vehicle_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('repasse_case_fuel_records');
        Schema::table('repasse_cases', function (Blueprint $table): void {
            $table->dropColumn(['odometer_at_purchase_km', 'fuel_type']);
        });
    }
};
