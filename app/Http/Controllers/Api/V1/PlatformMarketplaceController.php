<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\PlatformVehicleAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class PlatformMarketplaceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(['all', 'draft', 'pending_review', 'published', 'paused', 'rejected'])],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $query = DB::table('marketplace_listings as l')
            ->join('repasse_cases as c', function ($join): void {
                $join->on('c.id', '=', 'l.repasse_case_id')
                    ->on('c.tenant_id', '=', 'l.tenant_id');
            })
            ->join('tenants as company', 'company.id', '=', 'l.tenant_id')
            ->leftJoin('users as owner', function ($join): void {
                $join->on('owner.id', '=', 'l.created_by')
                    ->on('owner.tenant_id', '=', 'l.tenant_id');
            })
            ->select([
                'l.id', 'l.public_id', 'l.tenant_id', 'l.repasse_case_id', 'l.title',
                'l.seller_display_name', 'l.city', 'l.state', 'l.asking_price_cents',
                'l.status', 'l.submitted_at', 'l.reviewed_at', 'l.review_reason',
                'l.published_at', 'l.publication_expires_at', 'l.created_at', 'l.updated_at',
                'c.brand as vehicle_brand', 'c.model as vehicle_model',
                'company.name as company_name', 'owner.name as owner_name', 'owner.email as owner_email',
            ])
            ->selectSub(
                DB::table('marketplace_listing_media as lm')
                    ->join('repasse_case_evidence as e', function ($join): void {
                        $join->on('e.id', '=', 'lm.evidence_id')
                            ->on('e.tenant_id', '=', 'lm.tenant_id');
                    })
                    ->whereColumn('lm.marketplace_listing_id', 'l.id')->whereColumn('lm.tenant_id', 'l.tenant_id')->whereColumn('e.repasse_case_id', 'l.repasse_case_id')
                    ->whereNull('e.archived_at')
                    ->where('e.document_type', 'foto_veiculo')->whereIn('e.mime', \App\Services\MarketplaceListingService::PHOTO_MIMES)
                    ->selectRaw('COUNT(*)'),
                'media_count'
            );
        if (($filters['status'] ?? 'pending_review') !== 'all') {
            $query->where('l.status', $filters['status'] ?? 'pending_review');
        }
        $term = trim((string) ($filters['search'] ?? ''));
        if ($term !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
            $query->where(function (Builder $search) use ($escaped): void {
                $search->where('l.title', 'like', '%'.$escaped.'%')
                    ->orWhere('c.brand', 'like', '%'.$escaped.'%')
                    ->orWhere('c.model', 'like', '%'.$escaped.'%')
                    ->orWhere('company.name', 'like', '%'.$escaped.'%')
                    ->orWhere('owner.email', 'like', '%'.$escaped.'%');
            });
        }

        return response()->json($query->orderByDesc('l.updated_at')->orderByDesc('l.id')->paginate(25))
            ->header('Cache-Control', 'no-store, private');
    }

    public function review(Request $request, int $listing): JsonResponse
    {
        $data = PlatformVehicleAccess::confirmation($request, [
            'decision' => ['required', Rule::in(['approve', 'reject', 'suspend'])],
        ]);
        $actor = $request->user('api');

        $row = DB::transaction(function () use ($data, $actor, $listing): object {
            $current = DB::table('marketplace_listings')->where('id', $listing)->lockForUpdate()->first();
            abort_unless($current, 404);
            $case = DB::table('repasse_cases')->where('id', $current->repasse_case_id)->where('tenant_id', $current->tenant_id)->lockForUpdate()->first([
                'id', 'status', 'sold_on', 'admin_deleted_at',
            ]);
            abort_unless($case, 404);

            $next = match ($data['decision']) {
                'approve' => 'published',
                'reject' => 'rejected',
                'suspend' => 'paused',
            };
            if ($data['decision'] === 'approve') {
                if ($current->status !== 'pending_review') {
                    throw ValidationException::withMessages(['status' => 'Somente anúncios em análise podem ser aprovados.']);
                }
                if ($case->status !== 'draft' || $case->sold_on !== null || $case->admin_deleted_at !== null) {
                    throw ValidationException::withMessages(['listing' => 'O veículo não está disponível para publicação.']);
                }
                if (! $current->consent_at || $current->archived_at || ($current->publication_expires_at && now()->gte($current->publication_expires_at))
                    || ! DB::table('tenants')->where('id', $current->tenant_id)->where('is_active', true)->exists()) {
                    throw ValidationException::withMessages(['listing' => 'Consentimento, validade ou empresa indisponível. Solicite novo envio.']);
                }
                $hasMedia = DB::table('marketplace_listing_media as lm')
                    ->join('repasse_case_evidence as e', function ($join): void {
                        $join->on('e.id', '=', 'lm.evidence_id')
                            ->on('e.tenant_id', '=', 'lm.tenant_id');
                    })
                    ->where('lm.marketplace_listing_id', $listing)->where('lm.tenant_id', $current->tenant_id)->where('e.repasse_case_id', $current->repasse_case_id)
                    ->whereNull('e.archived_at')->where('e.document_type', 'foto_veiculo')->whereIn('e.mime', \App\Services\MarketplaceListingService::PHOTO_MIMES)->exists();
                if (! $hasMedia) {
                    throw ValidationException::withMessages(['media' => 'O anúncio precisa de ao menos uma foto válida.']);
                }
            }
            if ($data['decision'] === 'reject' && $current->status !== 'pending_review') {
                throw ValidationException::withMessages(['status' => 'Somente anúncios em análise podem ser recusados.']);
            }
            if ($data['decision'] === 'suspend' && $current->status !== 'published') {
                throw ValidationException::withMessages(['status' => 'Somente anúncios publicados podem ser suspensos.']);
            }

            $now = now();
            $updates = [
                'status' => $next,
                'reviewed_at' => $now,
                'reviewed_by' => $actor->getAuthIdentifier(),
                'review_reason' => $data['reason'] ?? null,
                'updated_at' => $now,
            ];
            if ($next === 'published') {
                $updates['published_at'] = $current->published_at ?? $now;
                $updates['publication_expires_at'] = $current->publication_expires_at ?? $now->copy()->addDays(30);
            }
            DB::table('marketplace_listings')->where('id', $listing)->update($updates);
            DB::table('marketplace_listing_events')->insert([
                'tenant_id' => $current->tenant_id,
                'marketplace_listing_id' => $listing,
                'actor_user_id' => $actor->getAuthIdentifier(),
                'event_type' => 'admin_'.$data['decision'],
                'from_status' => $current->status,
                'to_status' => $next,
                'note' => isset($data['reason']) ? trim((string) $data['reason']) : null,
                'created_at' => $now,
            ]);

            return DB::table('marketplace_listings')->where('id', $listing)->first();
        }, 3);

        return response()->json(['data' => $this->payload($row)])->header('Cache-Control', 'no-store, private');
    }

    public function reports(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['pending', 'resolved', 'all'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $query = DB::table('marketplace_listing_reports as r')
            ->join('marketplace_listings as l', 'l.id', '=', 'r.marketplace_listing_id')
            ->join('tenants as company', 'company.id', '=', 'l.tenant_id')
            ->leftJoin('users as reporter', 'reporter.id', '=', 'r.reporter_user_id')
            ->select([
                'r.id', 'r.marketplace_listing_id', 'r.category', 'r.details', 'r.status',
                'r.resolved_at', 'r.resolution', 'r.created_at',
                'l.public_id', 'l.title', 'l.status as listing_status',
                'company.name as company_name', 'reporter.name as reporter_name',
                'reporter.email as reporter_email',
            ]);
        if (($data['status'] ?? 'pending') !== 'all') {
            $query->where('r.status', $data['status'] ?? 'pending');
        }

        return response()->json($query->orderByDesc('r.id')->paginate(25))
            ->header('Cache-Control', 'no-store, private');
    }

    public function resolveReport(Request $request, int $report): JsonResponse
    {
        $data = PlatformVehicleAccess::confirmation($request, [
            'decision' => ['required', Rule::in(['dismiss', 'pause'])],
        ]);
        $actor = $request->user('api');

        $row = DB::transaction(function () use ($data, $actor, $report): object {
            $reportRow = DB::table('marketplace_listing_reports as r')
                ->where('r.id', $report)->lockForUpdate()->first([
                    'r.id', 'r.marketplace_listing_id', 'r.status',
                ]);
            abort_unless($reportRow, 404);
            if ($reportRow->status === 'resolved') {
                throw ValidationException::withMessages(['status' => 'Esta denúncia já foi revisada.']);
            }

            $listing = DB::table('marketplace_listings')->where('id', $reportRow->marketplace_listing_id)
                ->lockForUpdate()->first(['id', 'tenant_id', 'status']);
            abort_unless($listing, 404);
            $now = now();
            if ($data['decision'] === 'pause' && $listing->status === 'published') {
                DB::table('marketplace_listings')->where('id', $listing->id)->update([
                    'status' => 'paused', 'reviewed_at' => $now,
                    'reviewed_by' => $actor->getAuthIdentifier(),
                    'review_reason' => trim($data['reason']), 'updated_at' => $now,
                ]);
                DB::table('marketplace_listing_events')->insert([
                    'tenant_id' => $listing->tenant_id,
                    'marketplace_listing_id' => $listing->id,
                    'actor_user_id' => $actor->getAuthIdentifier(),
                    'event_type' => 'admin_report_pause', 'from_status' => 'published',
                    'to_status' => 'paused', 'note' => trim($data['reason']), 'created_at' => $now,
                ]);
            } elseif ($data['decision'] === 'pause') {
                throw ValidationException::withMessages([
                    'listing' => 'A publicação já não está ativa e não precisa ser pausada novamente.',
                ]);
            }

            DB::table('marketplace_listing_reports')->where('id', $report)->update([
                'status' => 'resolved', 'resolved_by' => $actor->getAuthIdentifier(),
                'resolved_at' => $now, 'resolution' => $data['decision'] === 'pause' ? 'paused' : 'dismissed',
                'updated_at' => $now,
            ]);

            DB::table('platform_client_audits')->insert([
                'actor_id' => $actor->getAuthIdentifier(), 'resource' => 'market_report', 'resource_id' => $report,
                'action' => 'report_resolved', 'reason' => trim($data['reason']),
                'before_json' => json_encode(['status' => $reportRow->status], JSON_THROW_ON_ERROR),
                'after_json' => json_encode(['status' => 'resolved', 'decision' => $data['decision']], JSON_THROW_ON_ERROR),
                'created_at' => $now,
            ]);
            return DB::table('marketplace_listing_reports')->where('id', $report)->first();
        }, 3);

        return response()->json(['data' => [
            'id' => (int) $row->id, 'status' => (string) $row->status,
            'resolution' => $row->resolution, 'resolved_at' => $row->resolved_at,
        ]])->header('Cache-Control', 'no-store, private');
    }

    private function payload(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'public_id' => (string) $row->public_id,
            'tenant_id' => (int) $row->tenant_id,
            'repasse_case_id' => (int) $row->repasse_case_id,
            'title' => (string) $row->title,
            'status' => (string) $row->status,
            'review_reason' => $row->review_reason,
            'reviewed_at' => $row->reviewed_at,
            'published_at' => $row->published_at,
        ];
    }
}
