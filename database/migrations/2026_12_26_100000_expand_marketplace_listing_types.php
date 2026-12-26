<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketplace_listings', function (Blueprint $table): void {
            // Existing rows are vehicle announcements. The source vehicle
            // becomes optional only for parts, accessories and services.
            $table->string('listing_type', 24)->default('vehicle')->after('public_id');
            $table->unsignedBigInteger('repasse_case_id')->nullable()->change();
            $table->dropUnique('marketplace_listing_tenant_case_unique');

            $table->string('category', 80)->nullable();
            $table->string('item_condition', 24)->nullable();
            $table->string('item_brand', 100)->nullable();
            $table->string('item_model', 120)->nullable();
            $table->string('part_number', 100)->nullable();
            $table->string('oem_code', 100)->nullable();
            $table->json('metadata')->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->string('price_type', 16)->default('fixed');
            $table->string('availability_status', 24)->default('available');
            $table->string('origin_type', 24)->nullable();

            $table->index(['tenant_id', 'listing_type', 'status', 'id'], 'marketplace_listing_tenant_type_status_idx');
            $table->index(['listing_type', 'category', 'state', 'city'], 'marketplace_listing_catalog_idx');
            $table->index(['tenant_id', 'repasse_case_id', 'listing_type'], 'marketplace_listing_source_idx');
        });

        Schema::table('marketplace_listing_media', function (Blueprint $table): void {
            // Vehicle photos continue to reference private evidence. Other
            // listing types can store their own optional marketplace photos.
            $table->unsignedBigInteger('evidence_id')->nullable()->change();
            $table->string('storage_path', 500)->nullable();
            $table->string('original_name', 180)->nullable();
            $table->string('mime', 80)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->index(['marketplace_listing_id', 'storage_path'], 'marketplace_media_direct_idx');
        });

        DB::table('marketplace_listings')->whereNull('asking_price_cents')->update(['price_type' => 'quote']);
    }

    public function down(): void
    {
        Schema::table('marketplace_listing_media', function (Blueprint $table): void {
            $table->dropIndex('marketplace_media_direct_idx');
            $table->dropColumn(['storage_path', 'original_name', 'mime', 'size_bytes']);
            $table->unsignedBigInteger('evidence_id')->nullable(false)->change();
        });

        Schema::table('marketplace_listings', function (Blueprint $table): void {
            $table->dropIndex('marketplace_listing_tenant_type_status_idx');
            $table->dropIndex('marketplace_listing_catalog_idx');
            $table->dropIndex('marketplace_listing_source_idx');
            $table->dropColumn([
                'listing_type', 'category', 'item_condition', 'item_brand', 'item_model',
                'part_number', 'oem_code', 'metadata', 'quantity', 'price_type',
                'availability_status', 'origin_type',
            ]);
            $table->unsignedBigInteger('repasse_case_id')->nullable(false)->change();
        });
    }
};
