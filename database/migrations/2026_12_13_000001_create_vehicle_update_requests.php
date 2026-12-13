<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicle_update_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('repasse_case_id')->constrained('repasse_cases')->restrictOnDelete();
            $table->uuid('request_key');
            $table->char('intent_sha256', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['tenant_id', 'request_key'], 'vehicle_update_tenant_request_unique');
            $table->index(['tenant_id', 'repasse_case_id'], 'vehicle_update_tenant_case_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_update_requests');
    }
};
