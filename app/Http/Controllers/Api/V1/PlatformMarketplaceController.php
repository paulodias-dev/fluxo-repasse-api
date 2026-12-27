<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\PlatformVehicleAccess;
use App\Services\MarketplaceListingService;
use App\Services\MediaStorage;
use Symfony\Component\HttpFoundation\Response;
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
        $filters = $this->filters($request);
        $query = $this->listings($filters);
        $this->applyStatus($query, $filters['status'] ?? 'pending_review');
        $this->applyActivity($query, $filters['activity'] ?? null);
        $this->selectEffective($query);

        return response()->json($query->orderByDesc('l.updated_at')->orderByDesc('l.id')->paginate(25))
            ->header('Cache-Control', 'no-store, private');
    }

    private function filters(Request $request, bool $reports = false): array
    {
        return $request->validate([
            'status' => ['sometimes', Rule::in($reports ? ['all', 'pending', 'resolved'] : ['all', 'draft', 'pending_review', 'published', 'paused', 'rejected', 'expired', 'unavailable'])],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'tenant_id' => ['sometimes', 'integer', 'min:1'],
            'listing_id' => ['sometimes', 'integer', 'min:1'],
            'listing_type' => ['sometimes', Rule::in(MarketplaceListingService::LISTING_TYPES)],
            'vehicle_type' => ['sometimes', Rule::in(['cars', 'motorcycles', 'trucks'])],
            'state' => ['sometimes', 'string', 'size:2'],
            'city' => ['sometimes', 'string', 'max:100'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
            'activity' => ['sometimes', Rule::in(['views', 'favorites', 'contacts', 'reports'])],
            'category' => ['sometimes', 'string', 'max:24'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
    }

    private function listings(array $filters): Builder
    {
        $query = DB::table('marketplace_listings as l')
            ->leftJoin('repasse_cases as c', function ($join): void {
                $join->on('c.id', '=', 'l.repasse_case_id')
                    ->on('c.tenant_id', '=', 'l.tenant_id');
            })
            ->join('tenants as company', 'company.id', '=', 'l.tenant_id')
            ->leftJoin('users as owner', function ($join): void {
                $join->on('owner.id', '=', 'l.created_by')
                    ->on('owner.tenant_id', '=', 'l.tenant_id');
            })
            ->select([
                'l.id', 'l.public_id', 'l.tenant_id', 'l.repasse_case_id', 'l.listing_type', 'l.title',
                'l.seller_display_name', 'l.city', 'l.state', 'l.asking_price_cents',
                'l.category', 'l.item_condition', 'l.item_brand', 'l.item_model', 'l.part_number',
                'l.status', 'l.submitted_at', 'l.reviewed_at', 'l.review_reason',
                'l.published_at', 'l.publication_expires_at', 'l.created_at', 'l.updated_at',
                'c.brand as vehicle_brand', 'c.model as vehicle_model',
                'company.name as company_name', 'owner.name as owner_name', 'owner.email as owner_email',
            ])
            ->selectSub(
                DB::table('marketplace_listing_media as lm')
                    ->leftJoin('repasse_case_evidence as e', function ($join): void {
                        $join->on('e.id', '=', 'lm.evidence_id')
                            ->on('e.tenant_id', '=', 'lm.tenant_id');
                    })
                    ->whereColumn('lm.marketplace_listing_id', 'l.id')->whereColumn('lm.tenant_id', 'l.tenant_id')
                    ->where(function (Builder $media): void {
                        $media->where(function (Builder $direct): void {
                            $direct->whereNotNull('lm.storage_path')->whereIn('lm.mime', MarketplaceListingService::PHOTO_MIMES);
                        })->orWhere(function (Builder $evidence): void {
                            $evidence->whereNotNull('lm.evidence_id')->whereColumn('e.repasse_case_id', 'l.repasse_case_id')
                                ->whereNull('e.archived_at')->where('e.document_type', 'foto_veiculo')
                                ->whereIn('e.mime', MarketplaceListingService::PHOTO_MIMES);
                        });
                    })
                    ->selectRaw('COUNT(*)'),
                'media_count'
            );
        foreach (['tenant_id' => 'l.tenant_id', 'listing_id' => 'l.id', 'listing_type' => 'l.listing_type', 'vehicle_type' => 'c.vehicle_type', 'state' => 'l.state', 'city' => 'l.city'] as $key => $column) {
            if (isset($filters[$key])) {
                $query->where($column, $key === 'state' ? strtoupper($filters[$key]) : $filters[$key]);
            }
        }
        if (isset($filters['from'])) {
            $query->where('l.created_at', '>=', $filters['from'].' 00:00:00');
        }
        if (isset($filters['to'])) {
            $query->where('l.created_at', '<=', $filters['to'].' 23:59:59');
        }
        $term = trim((string) ($filters['search'] ?? ''));
        if ($term !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
            $query->where(function (Builder $search) use ($escaped): void {
                $search->where('l.title', 'like', '%'.$escaped.'%')
                    ->orWhere('c.brand', 'like', '%'.$escaped.'%')
                    ->orWhere('c.model', 'like', '%'.$escaped.'%')
                    ->orWhere('l.item_brand', 'like', '%'.$escaped.'%')
                    ->orWhere('l.item_model', 'like', '%'.$escaped.'%')
                    ->orWhere('l.part_number', 'like', '%'.$escaped.'%')
                    ->orWhere('l.category', 'like', '%'.$escaped.'%')
                    ->orWhere('company.name', 'like', '%'.$escaped.'%')
                    ->orWhere('owner.email', 'like', '%'.$escaped.'%');
            });
        }

        return $query;
    }

    private function publicIds(): Builder
    {
        return app(MarketplaceListingService::class)->publicQuery()->select('l.id');
    }

    private function applyStatus(Builder $query, string $status): void
    {
        if ($status === 'all') {
            return;
        }
        if ($status === 'published') {
            $query->whereIn('l.id', $this->publicIds());
        } elseif ($status === 'expired') {
            $query->where('l.status', 'published')->where('l.publication_expires_at', '<=', now());
        } elseif ($status === 'unavailable') {
            $query->where('l.status', 'published')->whereNotIn('l.id', $this->publicIds())
                ->where(fn (Builder $q) => $q->whereNull('l.publication_expires_at')->orWhere('l.publication_expires_at', '>', now()));
        } else {
            $query->where('l.status', $status);
        }
    }

    private function selectEffective(Builder $query): void
    {
        $public = $this->publicIds();
        $query->addSelect('l.detail_views', 'c.vehicle_type')
            ->selectSub(DB::table('marketplace_favorites')->whereColumn('listing_id', 'l.id')->selectRaw('COUNT(*)'), 'favorite_count')
            ->selectSub(DB::table('marketplace_contacts')->whereColumn('listing_id', 'l.id')->selectRaw('COUNT(*)'), 'contact_count')
            ->selectSub(DB::table('marketplace_listing_reports')->whereColumn('marketplace_listing_id', 'l.id')->selectRaw('COUNT(*)'), 'report_count')
            ->selectSub(DB::table('marketplace_contact_reports as cr')->join('marketplace_contacts as mc', 'mc.id', '=', 'cr.contact_id')->whereColumn('mc.listing_id', 'l.id')->selectRaw('COUNT(*)'), 'contact_report_count')
            ->selectRaw("CASE WHEN l.status = 'published' AND l.publication_expires_at <= ? THEN 'expired' WHEN l.status = 'published' AND l.id NOT IN (".$public->toSql().") THEN 'unavailable' ELSE l.status END AS effective_status",
                [now(), ...$public->getBindings()]);
    }

    private function applyActivity(Builder $query, ?string $activity): void
    {
        if ($activity === 'views') {
            $query->where('l.detail_views', '>', 0);
        } elseif ($activity === 'favorites' || $activity === 'contacts') {
            $query->whereExists(DB::table($activity === 'favorites' ? 'marketplace_favorites' : 'marketplace_contacts')->whereColumn('listing_id', 'l.id')->selectRaw('1'));
        } elseif ($activity === 'reports') {
            $query->where(fn (Builder $q) => $q
                ->whereExists(DB::table('marketplace_listing_reports')->whereColumn('marketplace_listing_id', 'l.id')->selectRaw('1'))
                ->orWhereExists(DB::table('marketplace_contact_reports as cr')->join('marketplace_contacts as mc', 'mc.id', '=', 'cr.contact_id')->whereColumn('mc.listing_id', 'l.id')->selectRaw('1')));
        }
    }

    private function pendingAction(Builder $query, string $oldestExpression): array
    {
        $summary = (clone $query)
            ->selectRaw('COUNT(*) as action_count, MIN('.$oldestExpression.') as oldest_at')
            ->first();

        return [
            'count' => (int) ($summary?->action_count ?? 0),
            'oldest_at' => $summary?->oldest_at,
        ];
    }

    public function overview(Request $request): JsonResponse
    {
        $filters = $this->filters($request);
        $base = $this->listings($filters);
        $ids = (clone $base)->select('l.id');
        $counts = [];
        foreach (['draft', 'pending_review', 'published', 'paused', 'rejected', 'expired', 'unavailable'] as $status) {
            $q = clone $base;
            $this->applyStatus($q, $status);
            $counts[$status] = $q->count();
        }

        $pendingListings = clone $base;
        $this->applyStatus($pendingListings, 'pending_review');
        $pendingListingReports = DB::table('marketplace_listing_reports as r')
            ->join('marketplace_listings as l', 'l.id', '=', 'r.marketplace_listing_id')
            ->where('r.status', 'pending')
            ->whereIn('l.id', clone $ids);
        $pendingContactReports = DB::table('marketplace_contact_reports as r')
            ->join('marketplace_contacts as mc', 'mc.id', '=', 'r.contact_id')
            ->join('marketplace_listings as l', 'l.id', '=', 'mc.listing_id')
            ->where('r.status', 'pending')
            ->whereIn('l.id', clone $ids);

        return response()->json(['data' => [
            'statuses' => $counts,
            'detail_views' => (int) DB::table('marketplace_listings')->whereIn('id', clone $ids)->sum('detail_views'),
            'favorites' => DB::table('marketplace_favorites')->whereIn('listing_id', clone $ids)->count(),
            'contacts' => DB::table('marketplace_contacts')->whereIn('listing_id', clone $ids)->count(),
            'reports' => DB::table('marketplace_listing_reports')->whereIn('marketplace_listing_id', clone $ids)->count(),
            'contact_reports' => DB::table('marketplace_contact_reports as cr')->join('marketplace_contacts as mc', 'mc.id', '=', 'cr.contact_id')->whereIn('mc.listing_id', clone $ids)->count(),
            'pending_actions' => [
                'listing_review' => $this->pendingAction($pendingListings, 'COALESCE(l.submitted_at, l.created_at)'),
                'listing_reports' => $this->pendingAction($pendingListingReports, 'r.created_at'),
                'contact_reports' => $this->pendingAction($pendingContactReports, 'r.created_at'),
            ],
            'period_basis' => 'listing_created_at',
            'activity_basis' => 'lifetime_for_selected_listings',
        ]])->header('Cache-Control', 'no-store, private');
    }

    private function authorizedPhotos(int $listing): Builder
    {
        return DB::table('marketplace_listing_media as lm')
            ->join('marketplace_listings as l', function ($join): void {
                $join->on('l.id', '=', 'lm.marketplace_listing_id')->on('l.tenant_id', '=', 'lm.tenant_id');
            })
            ->leftJoin('repasse_case_evidence as e', function ($join): void {
                $join->on('e.id', '=', 'lm.evidence_id')->on('e.tenant_id', '=', 'l.tenant_id')->on('e.repasse_case_id', '=', 'l.repasse_case_id');
            })
            ->where('l.id', $listing)->whereIn('l.status', ['pending_review', 'published'])
            ->whereNotNull('l.consent_at')->whereNull('l.archived_at')
            ->where(function (Builder $media): void {
                $media->where(function (Builder $direct): void {
                    $direct->whereNotNull('lm.storage_path')->whereIn('lm.mime', MarketplaceListingService::PHOTO_MIMES);
                })->orWhere(function (Builder $evidence): void {
                    $evidence->whereNotNull('lm.evidence_id')->whereNull('e.archived_at')
                        ->where('e.document_type', 'foto_veiculo')->whereIn('e.mime', MarketplaceListingService::PHOTO_MIMES);
                });
            });
    }

    public function show(Request $request, int $listing): JsonResponse
    {
        $request->validate(['history_page' => ['sometimes', 'integer', 'min:1']]);
        $query = $this->listings(['listing_id' => $listing]);
        $this->selectEffective($query);
        $row = $query->addSelect(
            'l.description', 'l.consent_at', 'l.is_negotiable', 'l.price_type', 'l.category',
            'l.item_condition', 'l.item_brand', 'l.item_model', 'l.part_number', 'l.oem_code',
            'l.quantity', 'l.origin_type', 'l.metadata', 'l.availability_status',
            'c.model_year', 'c.vehicle_version'
        )->first();
        abort_unless($row, 404);
        $photos = $this->authorizedPhotos($listing)->orderByDesc('lm.is_cover')->orderBy('lm.display_order')->orderBy('lm.id')
            ->get(['lm.id', 'lm.is_cover', 'lm.display_order', 'lm.mime as direct_mime', 'e.mime as evidence_mime']);
        $history = DB::table('marketplace_listing_events')->where('marketplace_listing_id', $listing)->where('tenant_id', $row->tenant_id)
            ->orderByDesc('id')->paginate(25, ['id', 'event_type', 'from_status', 'to_status', 'note', 'actor_user_id', 'created_at'], 'history_page');
        return response()->json(['data' => $row, 'media' => $photos, 'history' => $history])
            ->header('Cache-Control', 'no-store, private');
    }

    public function photo(Request $request, int $listing, int $media, MediaStorage $storage): Response
    {
        PlatformVehicleAccess::mfa($request);
        $row = $this->authorizedPhotos($listing)->where('lm.id', $media)->first([
            DB::raw('COALESCE(lm.storage_path, e.storage_path) as storage_path'),
            DB::raw('COALESCE(lm.mime, e.mime) as mime'),
        ]);
        abort_unless($row && $storage->exists($row->storage_path), 404);
        DB::table('platform_client_audits')->insert([
            'actor_id' => $request->user('api')->id, 'resource' => 'market_listing', 'resource_id' => $listing,
            'action' => 'media_preview', 'reason' => 'Revisão de foto consentida para publicação.',
            'before_json' => json_encode([], JSON_THROW_ON_ERROR), 'after_json' => json_encode(['media_id' => $media], JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
        return $storage->response($row->storage_path, ['Content-Type' => $row->mime, 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function moderationData(Request $request, array $decisions, bool $reasonRequired, bool $requireMfa = true): array
    {
        $request->merge(['reason' => is_string($request->input('reason')) ? trim($request->input('reason')) : $request->input('reason')]);
        if ($requireMfa) {
            PlatformVehicleAccess::mfa($request);
        }
        return $request->validate([
            'decision' => ['required', Rule::in($decisions)],
            'reason' => $reasonRequired
                ? ['required', 'string', 'min:10', 'max:500']
                : ['sometimes', 'nullable', 'string', 'max:500'],
            'password' => ['prohibited'],
        ]);
    }

    public function review(Request $request, int $listing): JsonResponse
    {
        // Aprovar não exige senha nem segundo fator. O middleware ainda
        // valida o administrador global e o escopo moderation.write.
        $data = $this->moderationData($request, ['approve', 'reject', 'suspend'], false, false);
        if ($data['decision'] !== 'approve') {
            PlatformVehicleAccess::mfa($request);
        }
        $reason = trim((string) ($data['reason'] ?? ''));
        if ($data['decision'] !== 'approve' && strlen($reason) < 10) {
            throw ValidationException::withMessages([
                'reason' => 'Informe uma justificativa com pelo menos 10 caracteres para esta decisão.',
            ]);
        }
        // Aprovação não possui justificativa: mesmo que um cliente antigo envie
        // esse campo, ele não deve ser persistido como motivo de moderação.
        $data['reason'] = $data['decision'] === 'approve' ? null : $reason;
        $actor = $request->user('api');

        $row = DB::transaction(function () use ($data, $actor, $listing): object {
            $current = DB::table('marketplace_listings')->where('id', $listing)->lockForUpdate()->first();
            abort_unless($current, 404);
            $case = $current->repasse_case_id === null ? null : DB::table('repasse_cases')
                ->where('id', $current->repasse_case_id)->where('tenant_id', $current->tenant_id)
                ->lockForUpdate()->first(['id', 'status', 'sold_on', 'admin_deleted_at']);

            $next = match ($data['decision']) {
                'approve' => 'published',
                'reject' => 'rejected',
                'suspend' => 'paused',
            };
            if ($data['decision'] === 'approve') {
                if ($current->status !== 'pending_review') {
                    throw ValidationException::withMessages(['status' => 'Somente anúncios em análise podem ser aprovados.']);
                }
                if ($current->listing_type === 'vehicle'
                    && (! $case || $case->status !== 'draft' || $case->sold_on !== null || $case->admin_deleted_at !== null)) {
                    throw ValidationException::withMessages(['listing' => 'O veículo não está disponível para publicação.']);
                }
                if ($current->listing_type !== 'vehicle'
                    && ($current->availability_status ?? 'available') !== 'available') {
                    throw ValidationException::withMessages(['listing' => 'O item ou serviço precisa estar disponível para publicação.']);
                }
                if (! $current->consent_at || $current->archived_at || ($current->publication_expires_at && now()->gte($current->publication_expires_at))
                    || ! DB::table('tenants')->where('id', $current->tenant_id)->where('is_active', true)->exists()) {
                    throw ValidationException::withMessages(['listing' => 'Consentimento, validade ou empresa indisponível. Solicite novo envio.']);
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
                'review_reason' => $data['reason'],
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
                'note' => $data['reason'],
                'created_at' => $now,
            ]);

            return DB::table('marketplace_listings')->where('id', $listing)->first();
        }, 3);

        return response()->json(['data' => $this->payload($row)])->header('Cache-Control', 'no-store, private');
    }

    public function reports(Request $request): JsonResponse
    {
        $data = $this->filters($request, true);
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
        $query->whereIn('l.id', $this->listings($data)->select('l.id'));
        if (isset($data['category'])) {
            $query->where('r.category', $data['category']);
        }

        return response()->json($query->orderByDesc('r.id')->paginate(25))
            ->header('Cache-Control', 'no-store, private');
    }

    public function resolveReport(Request $request, int $report): JsonResponse
    {
        $data = $this->moderationData($request, ['dismiss', 'pause'], true);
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

    public function contactReports(Request $request): JsonResponse
    {
        $filters = $this->filters($request, true);
        $query = DB::table('marketplace_contact_reports as r')
            ->join('marketplace_contacts as mc', 'mc.id', '=', 'r.contact_id')
            ->join('marketplace_listings as l', 'l.id', '=', 'mc.listing_id')
            ->join('tenants as company', 'company.id', '=', 'l.tenant_id')
            ->whereIn('l.id', $this->listings($filters)->select('l.id'))
            ->select(['r.id', 'r.category', 'r.details', 'r.status', 'r.created_at', 'r.resolved_at', 'r.resolution',
                'l.id as marketplace_listing_id', 'l.title', 'l.status as listing_status', 'company.name as company_name', 'mc.admin_blocked_at'])
            ->selectSub(DB::table('platform_client_audits as a')->where('a.resource', 'market_contact_report')->where('a.action', 'report_resolved')->whereColumn('a.resource_id', 'r.id')->orderByDesc('a.id')->limit(1)->select('a.reason'), 'resolution_reason');
        if (($filters['status'] ?? 'pending') !== 'all') {
            $query->where('r.status', $filters['status'] ?? 'pending');
        }
        if (isset($filters['category'])) {
            $query->where('r.category', $filters['category']);
        }
        return response()->json($query->orderByDesc('r.id')->paginate(25))->header('Cache-Control', 'no-store, private');
    }

    public function resolveContactReport(Request $request, int $report): JsonResponse
    {
        $data = $this->moderationData($request, ['dismiss', 'restrict'], true);
        $actor = $request->user('api');
        DB::transaction(function () use ($data, $actor, $report): void {
            $row = DB::table('marketplace_contact_reports')->where('id', $report)->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_if($row->status !== 'pending', 409, 'Denúncia já revisada.');
            $contact = DB::table('marketplace_contacts')->where('id', $row->contact_id)->firstOrFail();
            DB::table('collab_conversations')->where('id', $contact->conversation_id)->lockForUpdate()->firstOrFail();
            $now = now();
            if ($data['decision'] === 'restrict') {
                DB::table('marketplace_contacts')->where('id', $contact->id)->update(['admin_blocked_at' => $now]);
            }
            DB::table('marketplace_contact_reports')->where('id', $report)->update([
                'status' => 'resolved', 'resolved_by' => $actor->id, 'resolved_at' => $now,
                'resolution' => $data['decision'], 'updated_at' => $now,
            ]);
            DB::table('platform_client_audits')->insert([
                'actor_id' => $actor->id, 'resource' => 'market_contact_report', 'resource_id' => $report,
                'action' => 'report_resolved', 'reason' => $data['reason'],
                'before_json' => json_encode(['status' => 'pending'], JSON_THROW_ON_ERROR),
                'after_json' => json_encode(['status' => 'resolved', 'decision' => $data['decision']], JSON_THROW_ON_ERROR), 'created_at' => $now,
            ]);
        }, 3);
        return response()->json(['data' => ['id' => $report, 'status' => 'resolved', 'resolution' => $data['decision']]])->header('Cache-Control', 'no-store, private');
    }

    private function payload(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'public_id' => (string) $row->public_id,
            'tenant_id' => (int) $row->tenant_id,
            'listing_type' => (string) ($row->listing_type ?? 'vehicle'),
            'repasse_case_id' => $row->repasse_case_id === null ? null : (int) $row->repasse_case_id,
            'title' => (string) $row->title,
            'status' => (string) $row->status,
            'review_reason' => $row->review_reason,
            'reviewed_at' => $row->reviewed_at,
            'published_at' => $row->published_at,
        ];
    }
}
