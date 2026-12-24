<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketplace_favorites', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('listing_id')->constrained('marketplace_listings')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['user_id', 'listing_id']);
            $table->index('listing_id');
        });
        Schema::create('marketplace_contacts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('listing_id')->constrained('marketplace_listings')->restrictOnDelete();
            $table->foreignId('conversation_id')->unique()->constrained('collab_conversations')->restrictOnDelete();
            $table->foreignId('buyer_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('buyer_tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('seller_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('seller_tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('listing_title', 180);
            $table->timestamp('buyer_blocked_at')->nullable();
            $table->timestamp('seller_blocked_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['listing_id', 'buyer_user_id', 'seller_user_id'], 'marketplace_contact_unique');
            $table->index(['buyer_user_id', 'created_at'], 'marketplace_contact_buyer_idx');
            $table->index(['seller_user_id', 'id'], 'marketplace_contact_seller_idx');
        });
        Schema::table('marketplace_listings', function (Blueprint $table): void {
            $table->unsignedBigInteger('detail_views')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_contacts');
        Schema::dropIfExists('marketplace_favorites');
        Schema::table('marketplace_listings', function (Blueprint $table): void {
            $table->dropColumn('detail_views');
        });
    }
};
