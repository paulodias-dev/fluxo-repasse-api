<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class VehicleLookupSnapshotService
{
    public function latest(
        int $tenant,
        string $productCode,
        string $inputHash,
        ?int $vehicleId = null,
    ): ?object {
        $query = DB::table('vehicle_lookup_snapshots')
            ->where('tenant_id', $tenant)
            ->where('product_code', $productCode)
            ->where('input_hash', $inputHash)
            ->whereIn('status', ['matched', 'not_found']);

        $this->scopeVehicle($query, $vehicleId);

        return $query->orderByDesc('consulted_at')->orderByDesc('id')->first();
    }

    public function history(
        int $tenant,
        string $productCode,
        string $inputHash,
        ?int $vehicleId = null,
        int $limit = 50,
    ): array {
        $query = DB::table('vehicle_lookup_snapshots')
            ->where('tenant_id', $tenant)
            ->where('product_code', $productCode)
            ->where('input_hash', $inputHash)
            ->whereIn('status', ['matched', 'not_found']);

        $this->scopeVehicle($query, $vehicleId);

        $rows = $query->orderByDesc('consulted_at')->orderByDesc('id')
            ->limit(max(1, min($limit, 100)))->get();
        $currentId = $rows->first()?->id;

        return $rows->map(fn (object $row): array => $this->present($row, (int) $row->id === (int) $currentId))
            ->values()->all();
    }

    public function store(
        int $tenant,
        int $userId,
        string $productCode,
        string $normalizedInput,
        string $inputHash,
        array $payload,
        ?string $providerCode,
        ?string $providerRequestId,
        ?int $lookupRequestId,
        ?int $vehicleId = null,
        string $status = 'matched',
    ): object {
        $status = in_array($status, ['matched', 'not_found'], true) ? $status : 'matched';
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        $now = now();
        $id = DB::table('vehicle_lookup_snapshots')->insertGetId([
            'tenant_id' => $tenant,
            'user_id' => $userId,
            'vehicle_id' => $vehicleId,
            'lookup_request_id' => $lookupRequestId,
            'product_code' => $productCode,
            'provider_code' => $providerCode,
            'normalized_input' => $normalizedInput,
            'input_hash' => $inputHash,
            'payload_hash' => hash('sha256', $encoded),
            'status' => $status,
            'provider_request_id' => $providerRequestId,
            'payload' => $encoded,
            'consulted_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return DB::table('vehicle_lookup_snapshots')->where('id', $id)->firstOrFail();
    }

    public function payload(object $snapshot): array
    {
        $payload = is_string($snapshot->payload)
            ? json_decode($snapshot->payload, true)
            : $snapshot->payload;

        return is_array($payload) ? $payload : [];
    }

    public function metadata(object $snapshot, bool $fromStorage, ?int $vehicleId = null): array
    {
        $count = DB::table('vehicle_lookup_snapshots')
            ->where('tenant_id', $snapshot->tenant_id)
            ->where('product_code', $snapshot->product_code)
            ->where('input_hash', $snapshot->input_hash)
            ->whereIn('status', ['matched', 'not_found']);
        $this->scopeVehicle($count, $vehicleId);

        return [
            'id' => (int) $snapshot->id,
            'product_code' => (string) $snapshot->product_code,
            'status' => (string) $snapshot->status,
            'input' => (string) $snapshot->normalized_input,
            'provider_code' => $snapshot->provider_code,
            'consulted_at' => Carbon::parse((string) $snapshot->consulted_at)->toIso8601String(),
            'history_count' => (int) $count->count(),
            'from_storage' => $fromStorage,
        ];
    }

    private function scopeVehicle(Builder $query, ?int $vehicleId): void
    {
        if ($vehicleId === null) {
            return;
        }

        $query->where(function (Builder $scoped) use ($vehicleId): void {
            $scoped->where('vehicle_id', $vehicleId)->orWhereNull('vehicle_id');
        });
    }

    private function present(object $row, bool $current): array
    {
        return [
            'id' => (int) $row->id,
            'product_code' => (string) $row->product_code,
            'status' => (string) $row->status,
            'input' => (string) $row->normalized_input,
            'provider_code' => $row->provider_code,
            'consulted_at' => Carbon::parse((string) $row->consulted_at)->toIso8601String(),
            'current' => $current,
            'payload' => $this->payload($row),
        ];
    }
}
