<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connection_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('connection_id')->constrained('user_connections')->restrictOnDelete();
            $table->foreignId('reporter_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('reported_id')->constrained('users')->restrictOnDelete();
            $table->string('category', 24);
            $table->string('status', 16)->default('pending');
            $table->foreignId('resolved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->string('resolution', 24)->nullable();
            $table->timestamps();
            $table->unique(['connection_id', 'reporter_id']);
            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connection_reports');
    }
};
