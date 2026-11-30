<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repasse_cases', function (Blueprint $table): void {
            $table->unsignedInteger('odometer_at_sale_km')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('repasse_cases', function (Blueprint $table): void {
            $table->dropColumn('odometer_at_sale_km');
        });
    }
};
