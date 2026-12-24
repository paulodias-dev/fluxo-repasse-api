<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketplace_contacts', function (Blueprint $table): void {
            $table->timestamp('admin_blocked_at')->nullable();
        });
        Schema::create('marketplace_contact_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contact_id')->constrained('marketplace_contacts')->restrictOnDelete();
            $table->foreignId('reporter_user_id')->constrained('users')->restrictOnDelete();
            $table->string('category', 24);
            $table->string('details', 500)->nullable();
            $table->string('status', 16)->default('pending');
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->string('resolution', 24)->nullable();
            $table->timestamps();
            $table->unique(['contact_id', 'reporter_user_id'], 'market_contact_report_unique');
            $table->index(['status', 'id'], 'market_contact_report_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_contact_reports');
        Schema::table('marketplace_contacts', function (Blueprint $table): void {
            $table->dropColumn('admin_blocked_at');
        });
    }
};
