<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lookup_products', function (Blueprint $table): void {
            $table->unsignedBigInteger('provider_cost_cents')->nullable()->after('provider_cost_units');
        });

        // Preserve the economics already configured before costs became product-specific.
        // New and edited products use the explicit value on lookup_products.
        if (Schema::hasColumn('lookup_providers', 'unit_cost_cents')) {
            DB::table('lookup_products as product')
                ->join('lookup_providers as provider', 'provider.code', '=', 'product.provider_code')
                ->whereNull('product.provider_cost_cents')
                ->whereNotNull('provider.unit_cost_cents')
                ->select('product.id', 'product.provider_cost_units', 'provider.unit_cost_cents')
                ->orderBy('product.id')
                ->get()
                ->each(function (object $row): void {
                    $cost = (int) round((float) $row->provider_cost_units * (int) $row->unit_cost_cents);
                    DB::table('lookup_products')->where('id', $row->id)->update(['provider_cost_cents' => $cost]);
                });
        }
    }

    public function down(): void
    {
        Schema::table('lookup_products', function (Blueprint $table): void {
            $table->dropColumn('provider_cost_cents');
        });
    }
};
