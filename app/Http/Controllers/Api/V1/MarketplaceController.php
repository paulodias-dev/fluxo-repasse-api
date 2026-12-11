<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\MarketplaceListingService;
use App\Services\MediaStorage;
use App\Support\TenantDB;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class MarketplaceController extends Controller
{
    public function __construct(
        private readonly MarketplaceListingService $marketplace,
        private readonly MediaStorage $media,
    ) {}

    public function publicIndex(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'vehicle_type' => ['sometimes', Rule::in(['cars', 'motorcycles', 'trucks'])],
            'brand' => ['sometimes', 'nullable', 'string', 'max:100'],
            'model' => ['sometimes', 'nullable', 'string', 'max:120'],
            'min_price_cents' => ['sometimes', 'integer', 'min:1', 'max:999999999999'],
            'max_price_cents' => ['sometimes', 'integer', 'min:1', 'max:999999999999'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        if (isset($filters['min_price_cents'], $filters['max_price_cents'])
            && $filters['min_price_cents'] > $filters['max_price_cents']) {
            throw ValidationException::withMessages([
                'max_price_cents' => 'O preço máximo não pode ser menor que o mínimo.',
            ]);
        }

        $query = $this->publicQuery();
        $term = trim((string) ($filters['search'] ?? ''));
        if ($term !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
            $query->where(function (Builder $search) use ($escaped): void {
                $search->where('l.title', 'like', '%'.$escaped.'%')
                    ->orWhere('l.description', 'like', '%'.$escaped.'%')
                    ->orWhere('c.brand', 'like', '%'.$escaped.'%')
                    ->orWhere('c.model', 'like', '%'.$escaped.'%')
                    ->orWhere('c.vehicle_version', 'like', '%'.$escaped.'%')
                    ->orWhere('l.city', 'like', '%'.$escaped.'%');
            });
        }
        if (! empty($filters['vehicle_type'])) {
            $query->where('c.vehicle_type', $filters['vehicle_type']);
        }
        foreach (['brand', 'model'] as $field) {
            if (trim((string) ($filters[$field] ?? '')) !== '') {
                $value = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $filters[$field]));
                $query->where('c.'.$field, 'like', '%'.$value.'%');
            }
        }
        if (isset($filters['min_price_cents'])) {
            $query->where('l.asking_price_cents', '>=', $filters['min_price_cents']);
        }
        if (isset($filters['max_price_cents'])) {
            $query->where('l.asking_price_cents', '<=', $filters['max_price_cents']);
        }

        $page = $query->orderByDesc('l.published_at')->orderByDesc('l.id')->paginate(18);
        $page->getCollection()->transform(fn (object $row): array => $this->publicPayload($row));

        return response()->json($page)->header('Cache-Control', 'public, max-age=60');
    }

    public function publicShow(string $publicId): JsonResponse
    {
        $row = $this->publicQuery()->where('l.public_id', $publicId)->first();
        abort_unless($row, 404);

        return response()->json(['data' => $this->publicPayload($row, true)])
            ->header('Cache-Control', 'public, max-age=60');
    }

    public function publicMedia(string $publicId, int $media): StreamedResponse
    {
        $listing = $this->publicQuery()->where('l.public_id', $publicId)->first();
        abort_unless($listing, 404);

        $file = DB::table('marketplace_listing_media as lm')
            ->join('marketplace_listings as l', 'l.id', '=', 'lm.marketplace_listing_id')
            ->join('repasse_case_evidence as e', function ($join): void {
                $join->on('e.id', '=', 'lm.evidence_id')
                    ->on('e.tenant_id', '=', 'l.tenant_id');
            })
            ->where('l.id', $listing->id)
            ->where('lm.id', $media)
            ->whereNull('e.archived_at')
            ->where('e.mime', 'like', 'image/%')
            ->first(['e.storage_path', 'e.mime']);
        abort_unless($file && $this->media->exists($file->storage_path), 404);

        return $this->media->response($file->storage_path, [
            'Content-Type' => $file->mime,
            'Cache-Control' => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function mine(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(['all', ...MarketplaceListingService::STATUSES])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $query = TenantDB::table('marketplace_listings as l')
            ->join('repasse_cases as c', function ($join): void {
                $join->on('c.id', '=', 'l.repasse_case_id')
                    ->on('c.tenant_id', '=', 'l.tenant_id');
            })
            ->select([
                'l.id', 'l.public_id', 'l.repasse_case_id', 'l.title', 'l.description',
                'l.seller_display_name', 'l.city', 'l.state', 'l.asking_price_cents',
                'l.is_negotiable', 'l.status', 'l.consent_at', 'l.submitted_at',
                'l.reviewed_at', 'l.review_reason', 'l.published_at',
                'l.publication_expires_at', 'l.created_at', 'l.updated_at',
                'c.brand as vehicle_brand', 'c.model as vehicle_model',
                'c.vehicle_type', 'c.vehicle_version', 'c.model_year', 'c.plate',
            ]);
        if (($filters['status'] ?? 'all') !== 'all') {
            $query->where('l.status', $filters['status']);
        }

        $page = $query->orderByDesc('l.updated_at')->orderByDesc('l.id')->paginate(20);
        $page->getCollection()->transform(fn (object $row): array => $this->privatePayloadWithVehicle($row));

        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): JsonResponse
    {
        MarketplaceListingService::rejectUnknown($request, [
            'repasse_case_id', 'title', 'description', 'seller_display_name',
            'city', 'state', 'asking_price_cents', 'is_negotiable',
        ]);
        $data = $request->validate([
            'repasse_case_id' => ['required', 'integer', 'min:1'],
            'title' => ['required', 'string', 'min:2', 'max:180'],
            'description' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'seller_display_name' => ['required', 'string', 'min:2', 'max:180'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'state' => ['sometimes', 'nullable', 'regex:/^[A-Za-z]{2}$/'],
            'asking_price_cents' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:999999999999'],
            'is_negotiable' => ['sometimes', 'boolean'],
        ]);
        $actor = $request->user('api');

        $id = DB::transaction(function () use ($request, $actor, $data): int {
            $this->marketplace->guardWrite($actor);
            $this->marketplace->writableCase((int) $data['repasse_case_id'], true);
            if (TenantDB::table('marketplace_listings')
                ->where('repasse_case_id', $data['repasse_case_id'])->exists()) {
                throw ValidationException::withMessages([
                    'repasse_case_id' => 'Este veículo já possui um anúncio.',
                ]);
            }

            $now = now();
            $id = TenantDB::table('marketplace_listings')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'repasse_case_id' => (int) $data['repasse_case_id'],
                'created_by' => $actor->getAuthIdentifier(),
                'updated_by' => $actor->getAuthIdentifier(),
                'title' => trim($data['title']),
                'description' => isset($data['description']) && $data['description'] !== null
                    ? trim((string) $data['description']) : null,
                'seller_display_name' => trim($data['seller_display_name']),
                'city' => isset($data['city']) && $data['city'] !== null ? trim((string) $data['city']) : null,
                'state' => isset($data['state']) && $data['state'] !== null ? strtoupper(trim((string) $data['state'])) : null,
                'asking_price_cents' => $data['asking_price_cents'] ?? null,
                'is_negotiable' => (bool) ($data['is_negotiable'] ?? true),
                'status' => 'draft',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->marketplace->event($id, $request, 'listing_created', null, 'draft');

            return $id;
        }, 3);

        return response()->json(['data' => $this->marketplace->privatePayload(
            $this->marketplace->listing($id)
        )], 201)->header('Cache-Control', 'no-store, private');
    }

    public function showMine(int $listing): JsonResponse
    {
        $row = $this->marketplace->listing($listing);
        $payload = $this->marketplace->privatePayload($row);
        $payload['vehicle'] = $this->vehiclePayload($row->repasse_case_id);

        return response()->json(['data' => $payload])->header('Cache-Control', 'no-store, private');
    }

    public function update(Request $request, int $listing): JsonResponse
    {
        MarketplaceListingService::rejectUnknown($request, [
            'title', 'description', 'seller_display_name', 'city', 'state',
            'asking_price_cents', 'is_negotiable',
        ]);
        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'min:2', 'max:180'],
            'description' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'seller_display_name' => ['sometimes', 'required', 'string', 'min:2', 'max:180'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'state' => ['sometimes', 'nullable', 'regex:/^[A-Za-z]{2}$/'],
            'asking_price_cents' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:999999999999'],
            'is_negotiable' => ['sometimes', 'boolean'],
        ]);
        if ($data === []) {
            throw ValidationException::withMessages(['listing' => 'Informe ao menos um campo para alterar.']);
        }
        $actor = $request->user('api');

        DB::transaction(function () use ($request, $actor, $listing, $data): void {
            $this->marketplace->guardWrite($actor);
            $row = $this->marketplace->listing($listing, true);
            $this->marketplace->editable($row);
            $this->marketplace->writableCase((int) $row->repasse_case_id, true);

            $updates = ['updated_by' => $actor->getAuthIdentifier(), 'updated_at' => now()];
            foreach (['title', 'seller_display_name', 'city'] as $field) {
                if (array_key_exists($field, $data)) {
                    $updates[$field] = $data[$field] === null ? null : trim((string) $data[$field]);
                }
            }
            if (array_key_exists('description', $data)) {
                $updates['description'] = $data['description'] === null ? null : trim((string) $data['description']);
            }
            if (array_key_exists('state', $data)) {
                $updates['state'] = $data['state'] === null ? null : strtoupper(trim((string) $data['state']));
            }
            foreach (['asking_price_cents', 'is_negotiable'] as $field) {
                if (array_key_exists($field, $data)) {
                    $updates[$field] = $data[$field];
                }
            }
            TenantDB::table('marketplace_listings')->where('id', $listing)->update($updates);
            $this->marketplace->event($listing, $request, 'listing_updated', $row->status, $row->status);
        }, 3);

        return response()->json(['data' => $this->marketplace->privatePayload(
            $this->marketplace->listing($listing)
        )])->header('Cache-Control', 'no-store, private');
    }

    public function attachMedia(Request $request, int $listing): JsonResponse
    {
        MarketplaceListingService::rejectUnknown($request, ['evidence_id', 'is_cover', 'display_order']);
        $data = $request->validate([
            'evidence_id' => ['required', 'integer', 'min:1'],
            'is_cover' => ['sometimes', 'boolean'],
            'display_order' => ['sometimes', 'integer', 'min:0', 'max:999'],
        ]);
        $actor = $request->user('api');

        DB::transaction(function () use ($request, $actor, $listing, $data): void {
            $this->marketplace->guardWrite($actor);
            $row = $this->marketplace->listing($listing, true);
            $this->marketplace->editable($row);
            $this->marketplace->writableCase((int) $row->repasse_case_id, true);
            $evidence = TenantDB::table('repasse_case_evidence')
                ->where('id', $data['evidence_id'])
                ->where('repasse_case_id', $row->repasse_case_id)
                ->whereNull('archived_at')
                ->where('mime', 'like', 'image/%')
                ->first();
            abort_unless($evidence, 404);
            if (TenantDB::table('marketplace_listing_media')
                ->where('marketplace_listing_id', $listing)
                ->where('evidence_id', $evidence->id)->exists()) {
                throw ValidationException::withMessages(['evidence_id' => 'Esta foto já foi autorizada no anúncio.']);
            }

            $isCover = (bool) ($data['is_cover'] ?? false);
            if ($isCover) {
                TenantDB::table('marketplace_listing_media')->where('marketplace_listing_id', $listing)
                    ->update(['is_cover' => false]);
            }
            $hasCover = TenantDB::table('marketplace_listing_media')
                ->where('marketplace_listing_id', $listing)->where('is_cover', true)->exists();
            TenantDB::table('marketplace_listing_media')->insertGetId([
                'marketplace_listing_id' => $listing,
                'evidence_id' => $evidence->id,
                'display_order' => (int) ($data['display_order'] ?? 0),
                'is_cover' => $isCover || ! $hasCover,
                'created_by' => $actor->getAuthIdentifier(),
                'created_at' => now(),
            ]);
            $this->marketplace->event($listing, $request, 'media_attached', $row->status, $row->status);
        }, 3);

        return response()->json(['data' => $this->marketplace->privatePayload(
            $this->marketplace->listing($listing)
        )])->header('Cache-Control', 'no-store, private');
    }

    public function detachMedia(Request $request, int $listing, int $media): JsonResponse
    {
        $actor = $request->user('api');
        DB::transaction(function () use ($request, $actor, $listing, $media): void {
            $this->marketplace->guardWrite($actor);
            $row = $this->marketplace->listing($listing, true);
            $this->marketplace->editable($row);
            $this->marketplace->writableCase((int) $row->repasse_case_id, true);
            $deleted = TenantDB::table('marketplace_listing_media')
                ->where('marketplace_listing_id', $listing)->where('id', $media)->delete();
            abort_unless($deleted, 404);
            $this->marketplace->event($listing, $request, 'media_detached', $row->status, $row->status);
        }, 3);

        return response()->json(['data' => $this->marketplace->privatePayload(
            $this->marketplace->listing($listing)
        )])->header('Cache-Control', 'no-store, private');
    }

    public function submit(Request $request, int $listing): JsonResponse
    {
        MarketplaceListingService::rejectUnknown($request, ['confirm_publication', 'expires_in_days']);
        $data = $request->validate([
            'confirm_publication' => ['required', 'boolean', Rule::in([true])],
            'expires_in_days' => ['sometimes', 'integer', 'min:7', 'max:90'],
        ]);
        $actor = $request->user('api');

        DB::transaction(function () use ($request, $actor, $listing, $data): void {
            $this->marketplace->guardWrite($actor);
            $row = $this->marketplace->listing($listing, true);
            $this->marketplace->editable($row);
            $this->marketplace->writableCase((int) $row->repasse_case_id, true);
            $media = TenantDB::table('marketplace_listing_media as lm')
                ->join('repasse_case_evidence as e', function ($join): void {
                    $join->on('e.id', '=', 'lm.evidence_id')
                        ->on('e.tenant_id', '=', 'lm.tenant_id');
                })
                ->where('lm.marketplace_listing_id', $listing)
                ->whereNull('e.archived_at')->where('e.mime', 'like', 'image/%')
                ->orderByDesc('lm.is_cover')->orderBy('lm.display_order')->orderBy('lm.id')
                ->get(['lm.id', 'lm.is_cover']);
            if ($media->isEmpty()) {
                throw ValidationException::withMessages([
                    'media' => 'Adicione ao menos uma foto autorizada antes de enviar o anúncio.',
                ]);
            }
            if (! $media->contains(fn (object $item): bool => (bool) $item->is_cover)) {
                TenantDB::table('marketplace_listing_media')->where('id', $media->first()->id)
                    ->update(['is_cover' => true]);
            }

            $now = now();
            TenantDB::table('marketplace_listings')->where('id', $listing)->update([
                'status' => 'pending_review',
                'consent_at' => $now,
                'consent_by' => $actor->getAuthIdentifier(),
                'submitted_at' => $now,
                'reviewed_at' => null,
                'reviewed_by' => null,
                'review_reason' => null,
                'published_at' => null,
                'publication_expires_at' => $now->copy()->addDays((int) ($data['expires_in_days'] ?? 30)),
                'updated_by' => $actor->getAuthIdentifier(),
                'updated_at' => $now,
            ]);
            $this->marketplace->event($listing, $request, 'submitted_for_review', $row->status, 'pending_review');
        }, 3);

        return response()->json(['data' => $this->marketplace->privatePayload(
            $this->marketplace->listing($listing)
        )])->header('Cache-Control', 'no-store, private');
    }

    public function withdraw(Request $request, int $listing): JsonResponse
    {
        $actor = $request->user('api');
        DB::transaction(function () use ($request, $actor, $listing): void {
            $this->marketplace->guardWrite($actor);
            $row = $this->marketplace->listing($listing, true);
            if ($row->status !== 'pending_review') {
                throw ValidationException::withMessages(['status' => 'Somente um anúncio em análise pode ser retirado.']);
            }
            TenantDB::table('marketplace_listings')->where('id', $listing)->update([
                'status' => 'draft', 'updated_by' => $actor->getAuthIdentifier(), 'updated_at' => now(),
            ]);
            $this->marketplace->event($listing, $request, 'review_withdrawn', 'pending_review', 'draft');
        }, 3);

        return response()->json(['data' => $this->marketplace->privatePayload(
            $this->marketplace->listing($listing)
        )])->header('Cache-Control', 'no-store, private');
    }

    public function pause(Request $request, int $listing): JsonResponse
    {
        $actor = $request->user('api');
        DB::transaction(function () use ($request, $actor, $listing): void {
            $this->marketplace->guardWrite($actor);
            $row = $this->marketplace->listing($listing, true);
            if ($row->status !== 'published') {
                throw ValidationException::withMessages(['status' => 'Somente um anúncio publicado pode ser pausado.']);
            }
            TenantDB::table('marketplace_listings')->where('id', $listing)->update([
                'status' => 'paused', 'updated_by' => $actor->getAuthIdentifier(), 'updated_at' => now(),
            ]);
            $this->marketplace->event($listing, $request, 'listing_paused', 'published', 'paused');
        }, 3);

        return response()->json(['data' => $this->marketplace->privatePayload(
            $this->marketplace->listing($listing)
        )])->header('Cache-Control', 'no-store, private');
    }

    public function report(Request $request, string $publicId): JsonResponse
    {
        MarketplaceListingService::rejectUnknown($request, ['category', 'details']);
        $data = $request->validate([
            'category' => ['required', Rule::in(['spam', 'fraud', 'misleading', 'privacy', 'other'])],
            'details' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        $listing = $this->publicQuery()->where('l.public_id', $publicId)->first();
        abort_unless($listing, 404);
        $reporter = $request->user('api');

        DB::transaction(function () use ($data, $listing, $reporter): void {
            if (DB::table('marketplace_listing_reports')->where('marketplace_listing_id', $listing->id)
                ->where('reporter_user_id', $reporter->id)->exists()) {
                abort(409, 'Você já denunciou este anúncio.');
            }
            DB::table('marketplace_listing_reports')->insert([
                'marketplace_listing_id' => $listing->id,
                'reporter_user_id' => $reporter->id,
                'category' => $data['category'],
                'details' => isset($data['details']) ? trim((string) $data['details']) : null,
                'status' => 'pending',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return response()->json(['message' => 'Denúncia enviada para análise.'], 201)
            ->header('Cache-Control', 'no-store, private');
    }

    private function publicQuery(): Builder
    {
        $cover = DB::table('marketplace_listing_media as lm')
            ->join('repasse_case_evidence as e', function ($join): void {
                $join->on('e.id', '=', 'lm.evidence_id')
                    ->on('e.tenant_id', '=', 'lm.tenant_id');
            })
            ->whereColumn('lm.marketplace_listing_id', 'l.id')
            ->whereNull('e.archived_at')->where('e.mime', 'like', 'image/%')
            ->orderByDesc('lm.is_cover')->orderBy('lm.display_order')->orderBy('lm.id')
            ->limit(1)->select('lm.id');

        return DB::table('marketplace_listings as l')
            ->join('repasse_cases as c', function ($join): void {
                $join->on('c.id', '=', 'l.repasse_case_id')
                    ->on('c.tenant_id', '=', 'l.tenant_id');
            })
            ->join('tenants as t', 't.id', '=', 'l.tenant_id')
            ->where('l.status', 'published')
            ->whereNull('l.archived_at')
            ->whereNotNull('l.published_at')
            ->where(function (Builder $expiry): void {
                $expiry->whereNull('l.publication_expires_at')
                    ->orWhere('l.publication_expires_at', '>', now());
            })
            ->where('c.status', 'draft')
            ->whereNull('c.sold_on')
            ->whereNull('c.admin_deleted_at')
            ->where('t.is_active', true)
            ->select([
                'l.id', 'l.public_id', 'l.title', 'l.description', 'l.seller_display_name',
                'l.city', 'l.state', 'l.asking_price_cents', 'l.is_negotiable',
                'l.published_at', 'l.publication_expires_at',
                'c.brand as vehicle_brand', 'c.model as vehicle_model', 'c.model_year',
                'c.vehicle_type', 'c.vehicle_version',
            ])
            ->selectSub($cover, 'cover_media_id');
    }

    private function publicPayload(object $row, bool $withMedia = false): array
    {
        $payload = [
            'public_id' => (string) $row->public_id,
            'title' => (string) $row->title,
            'description' => $row->description,
            'seller_display_name' => (string) $row->seller_display_name,
            'city' => $row->city,
            'state' => $row->state,
            'asking_price_cents' => $row->asking_price_cents === null ? null : (int) $row->asking_price_cents,
            'is_negotiable' => (bool) $row->is_negotiable,
            'published_at' => $row->published_at,
            'publication_expires_at' => $row->publication_expires_at,
            'vehicle' => [
                'brand' => $row->vehicle_brand,
                'model' => $row->vehicle_model,
                'model_year' => $row->model_year === null ? null : (int) $row->model_year,
                'vehicle_type' => $row->vehicle_type,
                'version' => $row->vehicle_version,
            ],
        ];
        if ($withMedia) {
            $payload['media'] = $this->publicMediaPayload((int) $row->id, (string) $row->public_id);
        } else {
            $payload['cover_url'] = $row->cover_media_id === null
                ? null : '/api/v1/marketplace/listings/'.$row->public_id.'/media/'.$row->cover_media_id;
        }

        return $payload;
    }

    private function publicMediaPayload(int $listingId, string $publicId): array
    {
        return DB::table('marketplace_listing_media as lm')
            ->join('repasse_case_evidence as e', function ($join): void {
                $join->on('e.id', '=', 'lm.evidence_id')
                    ->on('e.tenant_id', '=', 'lm.tenant_id');
            })
            ->where('lm.marketplace_listing_id', $listingId)
            ->whereNull('e.archived_at')->where('e.mime', 'like', 'image/%')
            ->orderByDesc('lm.is_cover')->orderBy('lm.display_order')->orderBy('lm.id')
            ->get(['lm.id', 'lm.is_cover', 'e.mime', 'e.size_bytes'])
            ->map(static fn (object $row): array => [
                'id' => (int) $row->id,
                'is_cover' => (bool) $row->is_cover,
                'mime' => (string) $row->mime,
                'size_bytes' => (int) $row->size_bytes,
                'url' => '/api/v1/marketplace/listings/'.$publicId.'/media/'.$row->id,
            ])->all();
    }

    private function privatePayloadWithVehicle(object $row): array
    {
        $payload = $this->marketplace->privatePayload($row);
        $payload['vehicle'] = [
            'id' => (int) $row->repasse_case_id,
            'brand' => $row->vehicle_brand,
            'model' => $row->vehicle_model,
            'model_year' => $row->model_year === null ? null : (int) $row->model_year,
            'vehicle_type' => $row->vehicle_type,
            'version' => $row->vehicle_version,
            'plate' => $row->plate,
        ];

        return $payload;
    }

    private function vehiclePayload(int $caseId): array
    {
        $case = TenantDB::table('repasse_cases')->where('id', $caseId)->firstOrFail();

        return [
            'id' => (int) $case->id,
            'brand' => $case->brand,
            'model' => $case->model,
            'model_year' => $case->model_year === null ? null : (int) $case->model_year,
            'vehicle_type' => $case->vehicle_type,
            'version' => $case->vehicle_version,
            'plate' => $case->plate,
        ];
    }
}
