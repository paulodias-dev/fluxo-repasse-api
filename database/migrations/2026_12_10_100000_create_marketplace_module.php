<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketplace_listings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->uuid('public_id')->unique();
            $table->foreignId('repasse_case_id')->constrained('repasse_cases')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 180);
            $table->text('description')->nullable();
            $table->string('seller_display_name', 180);
            $table->string('city', 100)->nullable();
            $table->char('state', 2)->nullable();
            // Preço de anúncio é separado do sale_amount_cents privado do veículo.
            $table->unsignedBigInteger('asking_price_cents')->nullable();
            $table->boolean('is_negotiable')->default(true);
            $table->string('status', 24)->default('draft');
            $table->timestamp('consent_at')->nullable();
            $table->foreignId('consent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('review_reason', 500)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('publication_expires_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'repasse_case_id'], 'marketplace_listing_tenant_case_unique');
            $table->index(['tenant_id', 'status', 'id'], 'marketplace_listing_tenant_status_idx');
            $table->index(['status', 'published_at', 'publication_expires_at'], 'marketplace_listing_public_idx');
        });

        Schema::create('marketplace_listing_media', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('marketplace_listing_id')->constrained('marketplace_listings')->cascadeOnDelete();
            $table->foreignId('evidence_id')->constrained('repasse_case_evidence')->restrictOnDelete();
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->boolean('is_cover')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['marketplace_listing_id', 'evidence_id'], 'marketplace_media_listing_evidence_unique');
            $table->index(['tenant_id', 'marketplace_listing_id', 'is_cover', 'display_order'], 'marketplace_media_listing_idx');
        });

        Schema::create('marketplace_listing_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('marketplace_listing_id')->constrained('marketplace_listings')->cascadeOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_type', 40);
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24)->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'marketplace_listing_id', 'id'], 'marketplace_events_listing_idx');
        });

        // Denúncias são globais: o operador da plataforma precisa revisar
        // publicações de qualquer empresa, sem expor dados financeiros.
        Schema::create('marketplace_listing_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('marketplace_listing_id')->constrained('marketplace_listings')->restrictOnDelete();
            $table->foreignId('reporter_user_id')->constrained('users')->restrictOnDelete();
            $table->string('category', 24);
            $table->string('details', 500)->nullable();
            $table->string('status', 16)->default('pending');
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->string('resolution', 24)->nullable();
            $table->timestamps();

            $table->unique(['marketplace_listing_id', 'reporter_user_id'], 'marketplace_report_listing_reporter_unique');
            $table->index(['status', 'id'], 'marketplace_report_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_listing_reports');
        Schema::dropIfExists('marketplace_listing_events');
        Schema::dropIfExists('marketplace_listing_media');
        Schema::dropIfExists('marketplace_listings');
    }
};
