<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up():void {
        foreach (['vehicle_collaboration_requests','vehicle_access_grants'] as $table)
            Schema::table($table,fn(Blueprint $t)=>$t->text('scope_json')->nullable());
    }
    public function down():void {
        foreach (['vehicle_collaboration_requests','vehicle_access_grants'] as $table)
            if(DB::table($table)->whereNotNull('scope_json')->exists())
                throw new RuntimeException('Rollback recusado: remover escopos ampliaria acessos ou perderia consentimento.');
        foreach (['vehicle_collaboration_requests','vehicle_access_grants'] as $table)
            Schema::table($table,fn(Blueprint $t)=>$t->dropColumn('scope_json'));
    }
};
