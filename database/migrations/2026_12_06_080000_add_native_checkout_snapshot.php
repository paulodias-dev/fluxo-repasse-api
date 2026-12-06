<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up():void {
        Schema::table('tenants',function(Blueprint $t){
            $t->text('store_checkout_snapshot')->nullable();
        });
    }
    public function down():void {
        if(DB::table('tenants')->whereNotNull('store_checkout_snapshot')->exists())
            throw new LogicException('Preserve as condições comerciais das compras pendentes antes de rollback.');
        Schema::table('tenants',fn(Blueprint $t)=>$t->dropColumn('store_checkout_snapshot'));
    }
};
