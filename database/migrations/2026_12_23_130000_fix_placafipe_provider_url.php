<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('lookup_providers')
            ->where('code', 'placaefipe')
            ->whereIn('base_url', [
                'https://api.placaefipe.com.br/v1/placas',
                'https://api.placafipe.com.br/v1/placas',
            ])
            ->update([
                'base_url' => 'https://api.placafipe.com.br',
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // The previous URL is not compatible with the documented API.
    }
};
