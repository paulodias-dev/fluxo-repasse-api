<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_operator_scopes', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained('users')->restrictOnDelete();
            $table->json('scopes');
            $table->timestamps();
        });
        Schema::create('platform_scope_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->json('before_scopes');
            $table->json('after_scopes');
            $table->string('reason', 250);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('platform_operator_scopes')->exists()
            || \Illuminate\Support\Facades\DB::table('platform_scope_events')->exists()) {
            throw new \RuntimeException('Rollback bloqueado: remover restrições restauraria privilégios administrativos.');
        }
        Schema::dropIfExists('platform_scope_events');
        Schema::dropIfExists('platform_operator_scopes');
    }
};
