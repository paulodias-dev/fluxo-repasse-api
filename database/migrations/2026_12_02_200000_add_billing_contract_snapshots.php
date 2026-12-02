<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void {
        Schema::table('saas_subscriptions',function(Blueprint $t){
            $t->string('plan_name_snapshot')->nullable();$t->unsignedInteger('vehicle_limit_snapshot')->nullable();$t->unsignedInteger('photo_limit_snapshot')->nullable();$t->timestamp('snapshot_at')->nullable();$t->timestamp('cancelled_at')->nullable();$t->uuid('checkout_request_key')->nullable();$t->unique(['tenant_id','checkout_request_key'],'saas_checkout_intent_unique');
        });
        // Existing subscriptions: preserve limits observed at migration, not a claim about their original contract.
        DB::table('saas_subscriptions')->orderBy('id')->chunk(200,function($rows){foreach($rows as $row){
            $p=DB::table('saas_plans')->find($row->plan_id);
            if($p)DB::table('saas_subscriptions')->where('id',$row->id)->update(['plan_name_snapshot'=>$p->name,'vehicle_limit_snapshot'=>$p->vehicle_limit,'photo_limit_snapshot'=>$p->photo_limit,'snapshot_at'=>now()]);
        }});
        Schema::table('saas_charges',function(Blueprint $t){$t->string('invoice_id',128)->nullable();$t->unsignedBigInteger('refunded_cents')->default(0);});
        Schema::create('saas_commercial_settings',function(Blueprint $t){$t->unsignedInteger('id')->primary();$t->boolean('checkout_enabled')->default(true);$t->timestamp('updated_at')->nullable();});
        DB::table('saas_commercial_settings')->insert(['id'=>1,'checkout_enabled'=>true,'updated_at'=>now()]);
        Schema::create('saas_billing_audits',function(Blueprint $t){
            $t->id();$t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();$t->string('event',80);$t->string('resource',40);$t->string('resource_id',128);$t->json('before_json')->nullable();$t->json('after_json')->nullable();$t->string('reason',500);$t->timestamp('created_at');$t->index(['resource','resource_id']);$t->index(['event','created_at']);
        });
    }
    public function down():void {
        throw new \LogicException('Rollback destrutivo de snapshots e auditoria recusado. Reverta o código preservando o histórico.');
    }
};
