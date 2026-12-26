<?php

namespace App\Services;

use App\Models\User;
use App\Support\TenantDB;
use Illuminate\Http\Request;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class MarketplaceListingService
{
    public const PHOTO_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public const STATUSES = ['draft', 'pending_review', 'published', 'paused', 'rejected'];

    public const LISTING_TYPES = ['vehicle', 'part', 'accessory', 'service'];

    public const CONDITIONS = ['new', 'used', 'refurbished', 'for_repair'];

    public const PRICE_TYPES = ['fixed', 'from', 'quote'];

    public const AVAILABILITY_STATUSES = ['available', 'reserved', 'sold', 'closed'];

    public function publicQuery(): Builder
    {
        $cover = DB::table('marketplace_listing_media as lm')
            ->leftJoin('repasse_case_evidence as e', function ($join): void {
                $join->on('e.id', '=', 'lm.evidence_id')
                    ->on('e.tenant_id', '=', 'lm.tenant_id');
            })
            ->whereColumn('lm.marketplace_listing_id', 'l.id')
            ->whereColumn('lm.tenant_id', 'l.tenant_id')
            ->where(function (Builder $media): void {
                $media->where(function (Builder $direct): void {
                    $direct->whereNotNull('lm.storage_path')->whereIn('lm.mime', self::PHOTO_MIMES);
                })->orWhere(function (Builder $evidence): void {
                    $evidence->whereNotNull('lm.evidence_id')
                        ->whereColumn('e.repasse_case_id', 'l.repasse_case_id')
                        ->whereNull('e.archived_at')
                        ->where('e.document_type', 'foto_veiculo')
                        ->whereIn('e.mime', self::PHOTO_MIMES);
                });
            })
            ->orderByDesc('lm.is_cover')->orderBy('lm.display_order')->orderBy('lm.id')
            ->limit(1)->select('lm.id');

        return DB::table('marketplace_listings as l')
            ->leftJoin('repasse_cases as c', function ($join): void {
                $join->on('c.id', '=', 'l.repasse_case_id')
                    ->on('c.tenant_id', '=', 'l.tenant_id');
            })
            ->join('tenants as t', 't.id', '=', 'l.tenant_id')
            ->where('l.status', 'published')
            ->whereNull('l.archived_at')
            ->whereNotNull('l.published_at')->whereNotNull('l.consent_at')
            ->where(function (Builder $expiry): void {
                $expiry->whereNull('l.publication_expires_at')
                    ->orWhere('l.publication_expires_at', '>', now());
            })
            ->where(function (Builder $availability): void {
                $availability->where('l.listing_type', '<>', 'vehicle')
                    ->orWhere(function (Builder $vehicle): void {
                        $vehicle->where('l.listing_type', 'vehicle')
                            ->whereNotNull('l.repasse_case_id')
                            ->where('c.status', 'draft')
                            ->whereNull('c.sold_on')
                            ->whereNull('c.admin_deleted_at');
                    });
            })
            ->where('l.availability_status', 'available')
            ->where('t.is_active', true)
            ->select([
                'l.id', 'l.public_id', 'l.listing_type', 'l.title', 'l.description', 'l.seller_display_name',
                'l.city', 'l.state', 'l.asking_price_cents', 'l.is_negotiable', 'l.price_type',
                'l.category', 'l.item_condition', 'l.item_brand', 'l.item_model',
                'l.part_number', 'l.oem_code', 'l.quantity', 'l.origin_type', 'l.metadata',
                'l.availability_status', 'l.repasse_case_id',
                'l.published_at', 'l.publication_expires_at',
                'c.brand as vehicle_brand', 'c.model as vehicle_model', 'c.model_year',
                'c.vehicle_type', 'c.vehicle_version',
            ])
            ->selectSub($cover, 'cover_media_id');
    }

    public function listing(int $id, bool $lock = false): object
    {
        $query = TenantDB::table('marketplace_listings')->where('id', $id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }

    public function editable(object $listing): void
    {
        if (! in_array((string) $listing->status, ['draft', 'rejected', 'paused'], true)) {
            throw ValidationException::withMessages([
                'status' => 'Pause ou retire o anúncio da análise antes de editá-lo.',
            ]);
        }
    }

    public function writableCase(int $caseId, bool $lock = false): object
    {
        $query = TenantDB::table('repasse_cases')
            ->where('id', $caseId)
            ->whereNull('admin_deleted_at');
        if ($lock) {
            $query->lockForUpdate();
        }
        $case = $query->first();
        if (! $case) {
            abort(404);
        }
        if ($case->status !== 'draft' || $case->sold_on !== null) {
            throw ValidationException::withMessages([
                'repasse_case_id' => 'Somente um veículo ativo e ainda não vendido pode ser anunciado.',
            ]);
        }

        VehicleSociety::assertMutable((int) $case->tenant_id, $caseId);
        return $case;
    }

    public function sourceCase(int $caseId, bool $lock = false): object
    {
        $query = TenantDB::table('repasse_cases')
            ->where('id', $caseId)
            ->whereNull('admin_deleted_at');
        if ($lock) {
            $query->lockForUpdate();
        }
        $case = $query->first();
        if (! $case) {
            abort(404);
        }

        return $case;
    }

    public function guardWrite(User $actor): void
    {
        WorkspacePilot::guardSecondaryWrite($actor, 'cases.manage');
    }

    public function event(
        int $listingId,
        Request $request,
        string $type,
        ?string $from,
        ?string $to,
        ?string $note = null,
    ): void {
        $listing = TenantDB::table('marketplace_listings')->where('id', $listingId)->firstOrFail();
        TenantDB::table('marketplace_listing_events')->insert([
            'marketplace_listing_id' => $listingId,
            'actor_user_id' => $request->user('api')?->getAuthIdentifier(),
            'event_type' => $type,
            'from_status' => $from,
            'to_status' => $to,
            'note' => $note,
            'created_at' => now(),
        ]);
    }

    public function media(int $listingId): array
    {
        return TenantDB::table('marketplace_listing_media as lm')
            ->leftJoin('repasse_case_evidence as e', function ($join): void {
                $join->on('e.id', '=', 'lm.evidence_id')
                    ->on('e.tenant_id', '=', 'lm.tenant_id');
            })
            ->join('marketplace_listings as l', function ($join): void {
                $join->on('l.id', '=', 'lm.marketplace_listing_id')->on('l.tenant_id', '=', 'lm.tenant_id');
            })
            ->where('lm.marketplace_listing_id', $listingId)
            ->where(function (Builder $media): void {
                $media->where(function (Builder $direct): void {
                    $direct->whereNotNull('lm.storage_path')->whereIn('lm.mime', self::PHOTO_MIMES);
                })->orWhere(function (Builder $evidence): void {
                    $evidence->whereNotNull('lm.evidence_id')
                        ->whereColumn('e.repasse_case_id', 'l.repasse_case_id')
                        ->whereNull('e.archived_at')
                        ->where('e.document_type', 'foto_veiculo')
                        ->whereIn('e.mime', self::PHOTO_MIMES);
                });
            })
            ->orderByDesc('lm.is_cover')
            ->orderBy('lm.display_order')
            ->orderBy('lm.id')
            ->get([
                'lm.id', 'lm.evidence_id', 'lm.display_order', 'lm.is_cover',
                'lm.storage_path as direct_storage_path', 'lm.original_name as direct_original_name',
                'lm.mime as direct_mime', 'lm.size_bytes as direct_size_bytes',
                'e.mime as evidence_mime', 'e.original_name as evidence_original_name',
                'e.storage_path as evidence_storage_path', 'e.size_bytes as evidence_size_bytes',
            ])->map(static fn (object $row): array => [
                'id' => (int) $row->id,
                'evidence_id' => $row->evidence_id === null ? null : (int) $row->evidence_id,
                'display_order' => (int) $row->display_order,
                'is_cover' => (bool) $row->is_cover,
                'mime' => (string) ($row->direct_mime ?? $row->evidence_mime),
                'original_name' => (string) ($row->direct_original_name ?? $row->evidence_original_name),
                'size_bytes' => (int) ($row->direct_size_bytes ?? $row->evidence_size_bytes ?? 0),
                'source' => $row->evidence_id === null ? 'listing' : 'vehicle',
            ])->all();
    }

    public function mediaRow(int $listingId, int $mediaId, bool $lock = false): ?object
    {
        $query = TenantDB::table('marketplace_listing_media as lm')
            ->leftJoin('repasse_case_evidence as e', function ($join): void {
                $join->on('e.id', '=', 'lm.evidence_id')
                    ->on('e.tenant_id', '=', 'lm.tenant_id');
            })
            ->join('marketplace_listings as l', function ($join): void {
                $join->on('l.id', '=', 'lm.marketplace_listing_id')
                    ->on('l.tenant_id', '=', 'lm.tenant_id');
            })
            ->where('lm.marketplace_listing_id', $listingId)
            ->where('lm.id', $mediaId)
            ->where(function (Builder $media): void {
                $media->whereNotNull('lm.storage_path')
                    ->orWhere(function (Builder $evidence): void {
                        $evidence->whereNotNull('lm.evidence_id')
                            ->whereColumn('e.repasse_case_id', 'l.repasse_case_id')
                            ->whereNull('e.archived_at')
                            ->where('e.document_type', 'foto_veiculo')
                            ->whereIn('e.mime', self::PHOTO_MIMES);
                    });
            })
            ->select([
                'lm.id', 'lm.evidence_id', 'lm.storage_path as direct_storage_path',
                'lm.mime as direct_mime', 'e.storage_path as evidence_storage_path',
                'e.mime as evidence_mime',
            ]);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function normalizeCover(int $listingId): void
    {
        $media = $this->media($listingId);
        TenantDB::table('marketplace_listing_media')->where('marketplace_listing_id', $listingId)->update(['is_cover' => false]);
        if ($media !== []) {
            TenantDB::table('marketplace_listing_media')->where('marketplace_listing_id', $listingId)
                ->where('id', $media[0]['id'])->update(['is_cover' => true]);
        }
    }

    public function privatePayload(object $listing): array
    {
        $case = $listing->repasse_case_id === null
            ? null
            : TenantDB::table('repasse_cases')->where('id', $listing->repasse_case_id)->first();
        $tenantActive = DB::table('tenants')->where('id', $listing->tenant_id)->where('is_active', true)->exists();
        $sourceAvailable = $case && $case->status === 'draft' && $case->sold_on === null && $case->admin_deleted_at === null;
        $available = $listing->listing_type !== 'vehicle'
            ? $tenantActive && ($listing->availability_status ?? 'available') === 'available'
            : (bool) $sourceAvailable && $tenantActive;
        $media = $this->media((int) $listing->id);
        $effective = ! $available ? ($listing->listing_type === 'vehicle' ? 'unavailable' : 'closed') : (
            $listing->status === 'published' && $listing->publication_expires_at && now()->gte($listing->publication_expires_at)
                ? 'expired' : ($listing->status === 'published' && (! $listing->consent_at || ! $listing->published_at || $listing->archived_at) ? 'unavailable' : $listing->status)
        );
        return [
            'effective_status' => $effective,
            'vehicle_available' => (bool) $available,
            'source_vehicle_available' => (bool) $sourceAvailable,
            'id' => (int) $listing->id,
            'public_id' => (string) $listing->public_id,
            'listing_type' => (string) ($listing->listing_type ?? 'vehicle'),
            'repasse_case_id' => $listing->repasse_case_id === null ? null : (int) $listing->repasse_case_id,
            'title' => (string) $listing->title,
            'description' => $listing->description,
            'seller_display_name' => (string) $listing->seller_display_name,
            'city' => $listing->city,
            'state' => $listing->state,
            'asking_price_cents' => $listing->asking_price_cents === null ? null : (int) $listing->asking_price_cents,
            'is_negotiable' => (bool) $listing->is_negotiable,
            'price_type' => (string) ($listing->price_type ?? ($listing->asking_price_cents === null ? 'quote' : 'fixed')),
            'category' => $listing->category,
            'item_condition' => $listing->item_condition,
            'item_brand' => $listing->item_brand,
            'item_model' => $listing->item_model,
            'part_number' => $listing->part_number,
            'oem_code' => $listing->oem_code,
            'quantity' => $listing->quantity === null ? 1 : (int) $listing->quantity,
            'origin_type' => $listing->origin_type,
            'availability_status' => (string) ($listing->availability_status ?? 'available'),
            'metadata' => $this->metadata($listing),
            'status' => (string) $listing->status,
            'consent_at' => $listing->consent_at,
            'submitted_at' => $listing->submitted_at,
            'reviewed_at' => $listing->reviewed_at,
            'review_reason' => $listing->review_reason,
            'published_at' => $listing->published_at,
            'publication_expires_at' => $listing->publication_expires_at,
            'created_at' => $listing->created_at,
            'updated_at' => $listing->updated_at,
            'media' => $media,
        ];
    }

    /** @return array<string, mixed> */
    public function metadata(object $listing): array
    {
        if (is_array($listing->metadata ?? null)) {
            return $listing->metadata;
        }
        $decoded = json_decode((string) ($listing->metadata ?? ''), true);

        return is_array($decoded) ? $decoded : [];
    }

    public static function rejectUnknown(Request $request, array $allowed): void
    {
        $unknown = array_diff(array_keys($request->all()), $allowed);
        if ($unknown !== []) {
            throw ValidationException::withMessages(
                array_fill_keys($unknown, 'Campo não permitido neste módulo.')
            );
        }
    }
}
