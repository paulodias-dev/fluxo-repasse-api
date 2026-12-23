<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class PlatformVehicleAccess
{
    public static function vehicle(int $id): object
    {
        return DB::table('repasse_cases')->where('id', $id)->firstOrFail([
            'id', 'tenant_id', 'created_by', 'title', 'status', 'admin_deleted_at', 'updated_at',
        ]);
    }

    public static function query(object $vehicle, string $table, string $column = 'repasse_case_id')
    {
        return DB::table($table)->where('tenant_id', $vehicle->tenant_id)->where($column, $vehicle->id);
    }

    public static function confirmation(Request $request, array $rules = []): array
    {
        self::mfa($request);
        $data = $request->validate([
            ...$rules,
            // Compatibility fields remain accepted when an older console sends
            // them, but the authenticated operator no longer needs to repeat
            // the login password or type a reason for every action.
            'password' => ['sometimes', 'nullable', 'string', 'max:1024'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        if (filled($data['password'] ?? null)) {
            abort_unless(Hash::check($data['password'], $request->user('api')->password), 403, 'Senha inválida.');
        }
        $reason = trim((string) ($data['reason'] ?? ''));
        $data['reason'] = $reason !== '' ? $reason : 'Intervenção administrativa pelo operador autenticado.';
        return $data;
    }

    public static function mfa(Request $request): void
    {
        if (! PlatformMfa::authorized($request)) {
            abort(response()->json(['message' => 'Confirme o segundo fator.', 'code' => 'platform_mfa_required'], 403)->header('Cache-Control', 'no-store, private'));
        }
    }

    public static function grant(Request $request, int $vehicle, string $reason): array
    {
        $until = now()->addMinutes(10);
        DB::transaction(function () use ($request, $vehicle, $reason, $until): void {
            DB::table('repasse_cases')->where('id', $vehicle)->lockForUpdate()->firstOrFail(['id']);
            DB::table('platform_vehicle_access')->where('actor_id', $request->user('api')->id)->where('vehicle_id', $vehicle)->where('jwt_hash', PlatformMfa::jwtHash($request))->where('expires_at', '>', now())->update(['expires_at' => now()]);
            DB::table('platform_vehicle_access')->insert(['actor_id' => $request->user('api')->id, 'vehicle_id' => $vehicle, 'jwt_hash' => PlatformMfa::jwtHash($request), 'mfa_hash' => hash('sha256', (string) $request->header('X-Platform-MFA')), 'reason' => trim($reason), 'expires_at' => $until, 'created_at' => now()]);
            self::audit($request, $vehicle, 'private_access_granted', $reason, [], ['expires_at' => $until->toIso8601String()]);
        });
        return ['expires_at' => $until->toIso8601String()];
    }

    public static function revoke(Request $request, int $vehicle): void
    {
        self::mfa($request);
        DB::transaction(function () use ($request, $vehicle): void {
            DB::table('repasse_cases')->where('id', $vehicle)->lockForUpdate()->firstOrFail(['id']);
            $grants = DB::table('platform_vehicle_access')->where('actor_id', $request->user('api')->id)
                ->where('vehicle_id', $vehicle)->where('jwt_hash', PlatformMfa::jwtHash($request))->where('expires_at', '>', now());
            foreach ($grants->get(['id', 'reason']) as $grant) {
                self::audit($request, $vehicle, 'private_access_revoked', $grant->reason, ['grant_id' => (int) $grant->id], []);
            }
            $grants->update(['expires_at' => now()]);
        });
    }

    public static function authorize(Request $request, int $vehicle, string $action): object
    {
        self::mfa($request);
        $row = self::vehicle($vehicle);
        $grant = DB::table('platform_vehicle_access')->where('actor_id', $request->user('api')->id)->where('vehicle_id', $vehicle)
            ->where('jwt_hash', PlatformMfa::jwtHash($request))->where('mfa_hash', hash('sha256', (string) $request->header('X-Platform-MFA')))->where('expires_at', '>', now())->orderByDesc('id')->first();
        if (! $grant) {
            abort(response()->json(['message' => 'Justifique o acesso privado a este veículo.', 'code' => 'vehicle_access_required'], 403)->header('Cache-Control', 'no-store, private'));
        }
        self::audit($request, $vehicle, $action, $grant->reason, [], ['grant_id' => (int) $grant->id]);
        return $row;
    }

    public static function audit(Request $request, int $vehicle, string $action, string $reason, array $before, array $after): void
    {
        DB::table('platform_client_audits')->insert([
            'actor_id' => $request->user('api')->id, 'resource' => 'vehicle', 'resource_id' => $vehicle,
            'action' => $action, 'reason' => trim($reason), 'before_json' => json_encode($before, JSON_THROW_ON_ERROR),
            'after_json' => json_encode($after, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }

    public static function lockedEditable(object $vehicle): object
    {
        $current = self::query($vehicle, 'repasse_cases', 'id')->lockForUpdate()->firstOrFail();
        abort_if($current->admin_deleted_at !== null || $current->status !== 'draft', 409, 'Ficha encerrada ou removida; alteração bloqueada.');
        VehicleSociety::assertMutable((int) $current->tenant_id, (int) $current->id);
        return $current;
    }

    public static function event(Request $request, object $vehicle, string $action, array $details): void
    {
        DB::table('repasse_case_events')->insert(['tenant_id' => $vehicle->tenant_id, 'repasse_case_id' => $vehicle->id,
            'actor_user_id' => $request->user('api')->id, 'event_type' => $action, 'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now()]);
    }
}
