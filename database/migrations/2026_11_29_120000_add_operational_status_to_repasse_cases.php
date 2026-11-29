<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repasse_cases', function (Blueprint $table): void {
            // `status` continues to represent the lifecycle of the dossier
            // (draft/archived). This field is the operational status shown to
            // the user and can evolve without weakening the existing guards.
            $table->string('operational_status', 32)
                ->default('ready_for_sale');
            $table->index(['operational_status', 'id']);
        });

        // Give existing records a meaningful operational label instead of
        // presenting an archived record as "ready for sale".
        DB::table('repasse_cases')
            ->where('status', 'archived')
            ->whereNotNull('sold_on')
            ->update(['operational_status' => 'sold']);
        DB::table('repasse_cases')
            ->where('status', 'archived')
            ->whereNull('sold_on')
            ->update(['operational_status' => 'completed']);
    }

    public function down(): void
    {
        Schema::table('repasse_cases', function (Blueprint $table): void {
            $table->dropIndex(['operational_status', 'id']);
            $table->dropColumn('operational_status');
        });
    }
};
