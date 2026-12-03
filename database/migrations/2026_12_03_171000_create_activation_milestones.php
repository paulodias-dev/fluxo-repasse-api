<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void {
        Schema::create('activation_milestones',function(Blueprint $t){
            $t->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('event',32);
            $t->timestamp('occurred_at');
            $t->primary(['tenant_id','event']);
            $t->index(['event','occurred_at']);
        });
    }
    public function down():void {Schema::dropIfExists('activation_milestones');}
};
