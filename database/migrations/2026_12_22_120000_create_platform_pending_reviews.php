<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_pending_reviews', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 32);
            $table->string('environment', 16);
            $table->string('resource_id', 64);
            $table->string('state', 16)->default('open');
            $table->unsignedInteger('revision')->default(0);
            $table->timestamps();
            $table->unique(['kind', 'environment', 'resource_id'], 'platform_pending_signal_unique');
        });
        Schema::create('platform_pending_review_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('review_id')->constrained('platform_pending_reviews');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('previous_state', 16);
            $table->string('state', 16);
            $table->unsignedInteger('revision');
            $table->string('reason', 500);
            $table->timestamp('created_at');
            $table->unique(['review_id', 'revision']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        throw new LogicException('Reversão destrutiva do histórico de acompanhamento recusada.');
    }
};
