<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_vehicle_access', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('vehicle_id')->constrained('repasse_cases')->restrictOnDelete();
            $table->char('jwt_hash', 64);
            $table->string('reason', 500);
            $table->timestamp('expires_at');
            $table->timestamp('created_at');
            $table->index(['actor_id', 'vehicle_id', 'expires_at'], 'platform_vehicle_access_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_vehicle_access');
    }
};
