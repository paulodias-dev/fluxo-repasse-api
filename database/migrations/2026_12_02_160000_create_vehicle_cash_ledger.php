<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('vehicle_finance_requests', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $t->uuid('request_key');
            $t->char('intent_sha256', 64);
            $t->foreignId('entry_id')->constrained('repasse_case_financial_entries')->restrictOnDelete();
            $t->timestamp('created_at');
            $t->unique(['tenant_id', 'request_key']);
        });
        Schema::create('vehicle_cash_movements', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $t->foreignId('repasse_case_id')->constrained('repasse_cases')->restrictOnDelete();
            $t->foreignId('entry_id')->nullable()->constrained('repasse_case_financial_entries')->restrictOnDelete();
            $t->string('source', 16); // entry, purchase, sale
            $t->string('kind', 8);
            $t->unsignedBigInteger('amount_cents');
            $t->date('effective_on');
            $t->date('original_due_on')->nullable();
            $t->uuid('request_key');
            $t->char('intent_sha256', 64);
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('counterparty_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('reversed_at')->nullable();
            $t->foreignId('reversed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->string('reverse_reason', 500)->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'request_key']);
            $t->index(['tenant_id','repasse_case_id','source','entry_id'], 'cash_source_idx');
            $t->index(['tenant_id','effective_on','kind'], 'cash_date_idx');
        });
    }
    public function down(): void
    {
        if (DB::table('vehicle_cash_movements')->exists() || DB::table('vehicle_finance_requests')->exists()) {
            throw new \LogicException('Preserve histórico e idempotência; rollback destrutivo recusado.');
        }
        Schema::dropIfExists('vehicle_cash_movements');
        Schema::dropIfExists('vehicle_finance_requests');
    }
};
