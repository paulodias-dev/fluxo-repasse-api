<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('saas_charges', function (Blueprint $t): void {
            $t->timestamp('cycle_started_at')->nullable();
            $t->timestamp('provider_verified_at')->nullable();
            $t->timestamp('reconcile_attempted_at')->nullable();
            $t->index(['environment','reconcile_attempted_at'], 'saas_charges_reconcile_lookup');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('saas_charges')->whereNotNull('cycle_started_at')->orWhereNotNull('provider_verified_at')->orWhereNotNull('reconcile_attempted_at')->exists()) {
            throw new \LogicException('Preserve as evidências de reconciliação antes do rollback.');
        }
        Schema::table('saas_charges', function (Blueprint $t): void {
            $t->dropIndex('saas_charges_reconcile_lookup');
            $t->dropColumn(['cycle_started_at','provider_verified_at','reconcile_attempted_at']);
        });
    }
};
