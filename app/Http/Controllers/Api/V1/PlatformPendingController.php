<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Platform\PendingConsoleRequest;
use App\Http\Requests\Platform\PendingReviewRequest;
use App\Services\PlatformClientDirectory;
use App\Services\PlatformMfa;
use App\Services\PlatformPendingSignals;
use App\Services\PlatformScopes;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class PlatformPendingController
{
    private function reply(mixed $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'no-store, private');
    }

    public function index(PendingConsoleRequest $request): JsonResponse
    {
        $v = $request->validated();
        $environment = $v['environment'] ?? 'production';
        $q = DB::query()->fromSub(PlatformPendingSignals::tracked($environment), 'pending');
        $counts = (clone $q)->select('kind', 'state')->selectRaw('COUNT(*) AS total')->groupBy('kind', 'state')->get();
        if (isset($v['kind'])) {
            $q->where('kind', $v['kind']);
        }
        if (isset($v['state'])) {
            $q->where('state', $v['state']);
        }
        PlatformClientDirectory::search($q, trim($v['search'] ?? ''), ['company_name', 'resource_id']);

        return $this->reply([
            'as_of' => now()->toIso8601String(), 'environment' => $environment, 'counts' => $counts,
            'items' => $q->orderByDesc('severity')->orderByDesc('source_at')->orderBy('kind')->orderBy('resource_id')->paginate($v['per_page'] ?? 25),
        ]);
    }

    public function history(PendingConsoleRequest $request): JsonResponse
    {
        $v = $request->validated();
        $q = DB::table('platform_pending_review_events as e')->join('platform_pending_reviews as r', 'r.id', '=', 'e.review_id')
            ->whereIn('r.environment', [$v['environment'] ?? 'production', 'platform']);
        if (isset($v['kind'])) {
            $q->where('r.kind', $v['kind']);
        }
        if (isset($v['state'])) {
            $q->where('e.state', $v['state']);
        }
        PlatformClientDirectory::search($q, trim($v['search'] ?? ''), ['r.resource_id']);

        return $this->reply($q->select('e.id', 'r.kind', 'r.resource_id', 'r.environment', 'e.actor_id', 'e.previous_state', 'e.state', 'e.revision', 'e.reason', 'e.created_at')
            ->orderByDesc('e.id')->paginate($v['per_page'] ?? 25));
    }

    public function review(PendingReviewRequest $request): JsonResponse
    {
        $v = $request->validated();
        abort_unless(in_array('operations.read', PlatformScopes::keys((int) $request->user('api')->id), true), 403);
        if (! PlatformMfa::authorized($request)) {
            return response()->json(['code' => 'platform_mfa_required', 'message' => 'Confirme o segundo fator para acompanhar a pendência.'], 403);
        }
        if (filled($v['password'] ?? null)) {
            abort_unless(Hash::check($v['password'], $request->user('api')->password), 403, 'Confirmação de senha inválida.');
        }
        $reason = trim((string) ($v['reason'] ?? ''));
        $v['reason'] = $reason !== '' ? $reason : 'Revisão de pendência pelo administrador autenticado.';
        $key = ['kind' => $v['kind'], 'environment' => $v['environment'], 'resource_id' => $v['resource_id']];
        $environment = $v['environment'] === 'platform' ? 'production' : $v['environment'];

        $result = DB::transaction(function () use ($key, $environment, $v, $request): array {
            // The submitted key must identify a currently observed signal, not an arbitrary resource.
            $signal = PlatformPendingSignals::live($environment)->where($key)->first();
            abort_unless($signal, 409, 'A condição não está mais presente. Atualize a central.');
            DB::table('platform_pending_reviews')->insertOrIgnore($key + ['state' => 'open', 'revision' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $row = DB::table('platform_pending_reviews')->where($key)->lockForUpdate()->firstOrFail();
            abort_unless((int) $row->revision === (int) $v['revision'], 409, 'A pendência foi revisada por outro operador. Atualize.');
            if ($row->state === $v['state']) {
                return ['state' => $row->state, 'revision' => (int) $row->revision];
            }
            $revision = (int) $row->revision + 1;
            DB::table('platform_pending_review_events')->insert([
                'review_id' => $row->id, 'actor_id' => $request->user('api')->id,
                'previous_state' => $row->state, 'state' => $v['state'], 'revision' => $revision,
                'reason' => trim($v['reason']), 'created_at' => now(),
            ]);
            DB::table('platform_pending_reviews')->where('id', $row->id)->update(['state' => $v['state'], 'revision' => $revision, 'updated_at' => now()]);

            return ['state' => $v['state'], 'revision' => $revision];
        });

        return $this->reply(['data' => $result, 'source_changed' => false]);
    }
}
