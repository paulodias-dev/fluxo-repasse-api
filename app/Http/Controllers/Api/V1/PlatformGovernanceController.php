<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\PlatformGovernance as Governance;
use App\Services\PlatformScopes;
use App\Services\PlatformVehicleAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class PlatformGovernanceController
{
    private function response($data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'no-store, private');
    }

    public function overview(Request $request): JsonResponse
    {
        $active = Governance::operators()->where('u.is_active', true)->where('t.is_active', true)->whereNull('u.privacy_closed_at');
        return $this->response(['data' => [
            'active' => (clone $active)->count(), 'integral' => (clone $active)->whereNull('s.user_id')->count(),
            'restricted' => (clone $active)->whereNotNull('s.user_id')->count(),
            'mfa_enrolled' => (clone $active)->whereNotNull('m.confirmed_at')->count(),
            'catalog' => PlatformScopes::KEYS, 'dependencies' => PlatformScopes::DEPENDENCIES,
            'can_manage' => Governance::writable((int) $request->user('api')->id),
        ]]);
    }

    public function operators(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', Rule::in(['active', 'inactive', 'integral', 'restricted'])],
            'search' => ['sometimes', 'nullable', 'string', 'max:120'], 'per_page' => ['sometimes', 'integer', 'min:10', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1']]);
        $query = Governance::operators();
        match ($data['status'] ?? '') {
            'active' => $query->where('u.is_active', true)->where('t.is_active', true)->whereNull('u.privacy_closed_at'),
            'inactive' => $query->where(fn ($q) => $q->where('u.is_active', false)->orWhere('t.is_active', false)->orWhereNotNull('u.privacy_closed_at')),
            'integral' => $query->whereNull('s.user_id'), 'restricted' => $query->whereNotNull('s.user_id'), default => null,
        };
        if (trim($data['search'] ?? '') !== '') $query->where('u.name', 'like', '%'.trim($data['search']).'%');
        $actor = (int) $request->user('api')->id;
        $writable = Governance::writable($actor);
        return $this->response($query->orderBy('u.id')->paginate($data['per_page'] ?? 25)->through(fn ($row) => Governance::pack($row, $actor, $writable)));
    }

    public function policy(Request $request, int $operator): JsonResponse
    {
        $data = PlatformVehicleAccess::confirmation($request, ['scopes' => ['present', 'array', 'max:23'],
            'scopes.*' => ['required', 'string', 'distinct', Rule::in(PlatformScopes::KEYS)],
            'expected_sha' => ['required', 'regex:/^[a-f0-9]{64}$/']]);
        abort_if(mb_strlen(trim($data['reason'])) > 250, 422, 'Justificativa de política: até 250 caracteres.');
        return $this->response(['data' => Governance::change($request, $operator, $data)]);
    }

    public function history(Request $request, int $operator): JsonResponse
    {
        $data = $request->validate(['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:10', 'max:100']]);
        abort_unless(Governance::operators()->where('u.id', $operator)->exists(), 404);
        return $this->response(DB::table('platform_scope_events')->where('user_id', $operator)->orderByDesc('id')
            ->paginate($data['per_page'] ?? 25, ['id', 'actor_id', 'origin', 'before_scopes', 'after_scopes', 'reason', 'created_at'])
            ->through(function ($row) {
                $row->before_scopes = json_decode($row->before_scopes, true);
                $row->after_scopes = json_decode($row->after_scopes, true);
                return $row;
            }));
    }

    public function audit(Request $request): JsonResponse
    {
        $data = $request->validate(['source' => ['sometimes', Rule::in(Governance::SOURCES)], 'actor_id' => ['sometimes', 'integer', 'min:1'],
            'from' => ['sometimes', 'date_format:Y-m-d'], 'to' => ['sometimes', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
            'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:10', 'max:100']]);
        $query = Governance::audit();
        foreach (['source', 'actor_id'] as $key) if (isset($data[$key])) $query->where($key, $data[$key]);
        if (isset($data['from'])) $query->where('created_at', '>=', $data['from'].' 00:00:00');
        if (isset($data['to'])) $query->where('created_at', '<=', $data['to'].' 23:59:59');
        return $this->response($query->orderByDesc('created_at')->orderBy('source')->orderByDesc('event_id')->paginate($data['per_page'] ?? 25));
    }
}
