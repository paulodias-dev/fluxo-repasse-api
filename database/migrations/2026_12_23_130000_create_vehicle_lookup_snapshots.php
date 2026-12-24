<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicle_lookup_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained('repasse_cases')->nullOnDelete();
            $table->foreignId('lookup_request_id')->nullable()->constrained('lookup_requests')->nullOnDelete();
            $table->string('product_code', 60);
            $table->string('provider_code', 60)->nullable();
            $table->string('normalized_input', 180);
            $table->char('input_hash', 64);
            $table->char('payload_hash', 64);
            $table->string('status', 20)->default('matched');
            $table->string('provider_request_id', 180)->nullable();
            $table->json('payload');
            $table->timestamp('consulted_at');
            $table->timestamps();

            $table->index(
                ['tenant_id', 'product_code', 'input_hash', 'consulted_at'],
                'vehicle_lookup_snapshots_lookup_idx'
            );
            $table->index(
                ['tenant_id', 'vehicle_id', 'product_code', 'consulted_at'],
                'vehicle_lookup_snapshots_vehicle_idx'
            );
        });

        // Registros anteriores já representam consultas concluídas. A migração
        // os transforma em snapshots permanentes sem alterar a tabela de cobrança.
        $legacy = DB::table('lookup_requests')
            ->whereIn('status', ['succeeded', 'not_found'])
            ->whereNotNull('response_summary')
            ->orderBy('id')
            ->get();

        foreach ($legacy as $request) {
            $payload = is_string($request->response_summary)
                ? json_decode($request->response_summary, true)
                : $request->response_summary;
            if (! is_array($payload)) {
                continue;
            }

            $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
            DB::table('vehicle_lookup_snapshots')->insert([
                'tenant_id' => $request->tenant_id,
                'user_id' => $request->user_id,
                'lookup_request_id' => $request->id,
                'product_code' => $request->product_code,
                'provider_code' => $request->provider_code,
                'normalized_input' => $request->normalized_input,
                'input_hash' => $request->input_hash,
                'payload_hash' => hash('sha256', $encoded),
                'status' => $request->status === 'not_found' ? 'not_found' : 'matched',
                'provider_request_id' => $request->provider_request_id,
                'payload' => $encoded,
                'consulted_at' => $request->updated_at ?? $request->created_at,
                'created_at' => $request->created_at,
                'updated_at' => $request->updated_at,
            ]);
        }
    }

    public function down(): void
    {
        // Resultados de consultas são histórico operacional e não podem ser
        // removidos por rollback automático.
        throw new \LogicException('A tabela vehicle_lookup_snapshots é histórica e não pode ser removida automaticamente.');
    }
};
