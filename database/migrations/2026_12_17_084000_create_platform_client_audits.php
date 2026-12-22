<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_client_audits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('resource', 16);
            $table->unsignedBigInteger('resource_id');
            $table->string('action', 40);
            $table->string('reason', 500);
            $table->json('before_json');
            $table->json('after_json');
            $table->timestamp('created_at');
            $table->index(['resource', 'resource_id', 'id'], 'platform_client_audit_resource');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_client_audits');
    }
};
