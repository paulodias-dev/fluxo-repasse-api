<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repasse_cases', function (Blueprint $table): void {
            $table->string('buyer_cpf', 14)->nullable()->after('buyer_name');
            $table->string('buyer_phone', 20)->nullable()->after('buyer_cpf');
        });
    }

    public function down(): void
    {
        Schema::table('repasse_cases', function (Blueprint $table): void {
            $table->dropColumn(['buyer_cpf', 'buyer_phone']);
        });
    }
};
