<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('vehicle_society_agreements', function(Blueprint $t):void {
            $t->id(); $t->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $t->foreignId('vehicle_id')->constrained('repasse_cases')->restrictOnDelete();
            $t->unsignedInteger('version'); $t->string('state',20);
            $t->string('mode',20); $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->uuid('request_key'); $t->char('intent_sha256',64);
            $t->timestamps(); $t->unique(['vehicle_id','version']); $t->unique(['tenant_id','request_key']);
            $t->index(['tenant_id','vehicle_id','state']);
        });
        Schema::create('vehicle_society_members', function(Blueprint $t):void {
            $t->id(); $t->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $t->foreignId('agreement_id')->constrained('vehicle_society_agreements')->restrictOnDelete();
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('share_bps'); $t->unsignedBigInteger('agreed_capital_cents')->nullable();
            $t->string('decision',16); $t->timestamp('decided_at')->nullable();
            $t->unique(['agreement_id','user_id']); $t->index(['user_id','agreement_id']);
        });
        Schema::create('vehicle_society_movements', function(Blueprint $t):void {
            $t->id(); $t->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $t->foreignId('vehicle_id')->constrained('repasse_cases')->restrictOnDelete();
            $t->foreignId('agreement_id')->constrained('vehicle_society_agreements')->restrictOnDelete();
            $t->foreignId('member_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('entry_id')->nullable()->constrained('repasse_case_financial_entries')->restrictOnDelete();
            $t->string('kind',24); $t->unsignedBigInteger('amount_cents'); $t->date('effective_on');
            $t->string('state',20); $t->string('reason',500); $t->uuid('request_key'); $t->char('intent_sha256',64);
            $t->timestamp('decided_at')->nullable(); $t->timestamp('reversal_requested_at')->nullable();
            $t->foreignId('reversal_requested_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->string('reversal_reason',500)->nullable(); $t->timestamp('reversed_at')->nullable();
            $t->timestamps(); $t->unique(['tenant_id','request_key']); $t->index(['vehicle_id','member_id','state']);
        });
    }
    public function down():void {
        foreach(['vehicle_society_movements','vehicle_society_members','vehicle_society_agreements'] as $table)
            if(DB::table($table)->exists())throw new \LogicException('Preserve os acordos e históricos antes de rollback.');
        Schema::dropIfExists('vehicle_society_movements'); Schema::dropIfExists('vehicle_society_members'); Schema::dropIfExists('vehicle_society_agreements');
    }
};
