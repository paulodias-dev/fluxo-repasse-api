<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {
    Schema::create('vehicle_society_closeouts',function(Blueprint $t){
      $t->id();$t->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();$t->foreignId('vehicle_id')->constrained('repasse_cases')->restrictOnDelete();$t->foreignId('agreement_id')->constrained('vehicle_society_agreements')->restrictOnDelete();
      $t->foreignId('created_by')->constrained('users')->restrictOnDelete();$t->uuid('request_key');$t->char('snapshot_sha256',64);$t->json('snapshot_json');$t->string('state',20);$t->string('reason',500);$t->string('reopen_reason',500)->nullable();$t->timestamp('confirmed_at')->nullable();$t->timestamp('reversed_at')->nullable();$t->timestamps();
      $t->unique(['tenant_id','request_key']);$t->index(['tenant_id','vehicle_id','state']);
    });
    Schema::create('vehicle_society_closeout_members',function(Blueprint $t){
      $t->id();$t->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();$t->foreignId('closeout_id')->constrained('vehicle_society_closeouts')->restrictOnDelete();$t->foreignId('user_id')->constrained('users')->restrictOnDelete();$t->bigInteger('net_cents');$t->string('decision',16)->default('pending');$t->timestamp('decided_at')->nullable();$t->timestamp('reopen_accepted_at')->nullable();$t->unique(['closeout_id','user_id']);
    });
 }
 public function down():void {throw new \LogicException('Preserve o histórico de acertos societários.');}
};
