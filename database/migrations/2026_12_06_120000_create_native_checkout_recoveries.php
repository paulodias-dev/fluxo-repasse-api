<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('native_checkout_recoveries', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->unsignedBigInteger('tenant_id')->index();
            $t->char('fingerprint',64)->unique();
            $t->char('account_hash',64)->index();
            $t->string('channel',24);
            $t->string('product_id',120);
            $t->string('base_plan',100)->nullable();
            $t->unsignedBigInteger('plan_id');
            $t->string('period',12);
            $t->json('snapshot');
            $t->string('status',24)->default('requested');
            $t->unsignedBigInteger('requested_by');
            $t->unsignedBigInteger('resolved_by')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
            $t->index(['tenant_id','status']);
            $t->index(['channel','product_id','status']);
        });
    }
    public function down(): void { throw new \LogicException('Preserve o histórico de recuperação e os contratos de loja.'); }
};
