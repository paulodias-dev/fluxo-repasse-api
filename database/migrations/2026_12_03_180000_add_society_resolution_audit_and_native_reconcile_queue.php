<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void {
        Schema::create('vehicle_society_resolution_events',function(Blueprint $t){
            $t->id();
            $t->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $t->foreignId('vehicle_id')->constrained('repasse_cases')->restrictOnDelete();
            $t->foreignId('movement_id')->constrained('vehicle_society_movements')->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->string('event',32);
            $t->string('reason',500);
            $t->timestamp('created_at');
            $t->index(['tenant_id','vehicle_id','movement_id'],'society_resolution_scope_idx');
        });
        Schema::table('saas_subscriptions',function(Blueprint $t){
            $t->timestamp('native_reconcile_attempted_at')->nullable();
            $t->string('native_reconcile_outcome',16)->nullable();
            $t->index(['environment','native_reconcile_attempted_at'],'native_reconcile_queue_idx');
        });
    }
    public function down(): void {
        if(DB::table('vehicle_society_resolution_events')->exists())throw new LogicException('Preserve a auditoria societária antes de rollback.');
        Schema::dropIfExists('vehicle_society_resolution_events');
        Schema::table('saas_subscriptions',function(Blueprint $t){
            $t->dropIndex('native_reconcile_queue_idx');
            $t->dropColumn(['native_reconcile_attempted_at','native_reconcile_outcome']);
        });
    }
};
