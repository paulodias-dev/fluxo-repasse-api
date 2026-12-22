<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('platform_scope_events', function (Blueprint $table): void {
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('origin', 16)->default('cli');
            $table->index(['user_id', 'id']);
        });
        Schema::table('platform_vehicle_access', function (Blueprint $table): void {
            $table->char('mfa_hash', 64)->nullable();
        });
        Schema::create('platform_privacy_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('deletion_id')->constrained('account_deletion_requests')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decision', 32);
            $table->string('request_status', 32);
            $table->json('blockers');
            $table->string('reason', 500);
            $table->timestamp('created_at');
            $table->index(['deletion_id', 'id']);
        });
    }

    public function down(): void
    {
        throw new LogicException('Preserve as restrições, vínculos MFA e histórico de governança.');
    }
};
