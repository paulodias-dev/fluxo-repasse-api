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

    public function publicQuery(): Builder
    {
        $cover = DB::table('marketplace_listing_media as lm')
            ->join('repasse_case_evidence as e', function ($join): void {
                $join->on('e.id', '=', 'lm.evidence_id')
                    ->on('e.tenant_id', '=', 'lm.tenant_id');
            })
            ->whereColumn('lm.marketplace_listing_id', 'l.id')->whereColumn('lm.tenant_id', 'l.tenant_id')->whereColumn('e.repasse_case_id', 'l.repasse_case_id')
            ->whereNull('e.archived_at')->where('e.document_type', 'foto_veiculo')->whereIn('e.mime', MarketplaceListingService::PHOTO_MIMES)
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
            ->whereNotNull('l.published_at')->whereNotNull('l.consent_at')->whereExists((clone $cover)->reorder()->selectRaw('1'))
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
            ->join('repasse_case_evidence as e', function ($join): void {
                $join->on('e.id', '=', 'lm.evidence_id')
                    ->on('e.tenant_id', '=', 'lm.tenant_id');
            })
            ->join('marketplace_listings as l', function ($join): void {
                $join->on('l.id', '=', 'lm.marketplace_listing_id')->on('l.tenant_id', '=', 'lm.tenant_id');
            })
            ->where('lm.marketplace_listing_id', $listingId)->whereColumn('e.repasse_case_id', 'l.repasse_case_id')
            ->whereNull('e.archived_at')
            ->where('e.document_type', 'foto_veiculo')->whereIn('e.mime', self::PHOTO_MIMES)
            ->orderByDesc('lm.is_cover')
            ->orderBy('lm.display_order')
            ->orderBy('lm.id')
            ->get([
                'lm.id', 'lm.evidence_id', 'lm.display_order', 'lm.is_cover',
                'e.mime', 'e.original_name', 'e.storage_path', 'e.size_bytes',
            ])->map(static fn (object $row): array => [
                'id' => (int) $row->id,
                'evidence_id' => (int) $row->evidence_id,
                'display_order' => (int) $row->display_order,
                'is_cover' => (bool) $row->is_cover,
                'mime' => (string) $row->mime,
                'original_name' => (string) $row->original_name,
                'size_bytes' => (int) $row->size_bytes,
            ])->all();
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
        $case = TenantDB::table('repasse_cases')->where('id', $listing->repasse_case_id)->first();
        $available = $case && $case->status === 'draft' && $case->sold_on === null && $case->admin_deleted_at === null
            && DB::table('tenants')->where('id', $listing->tenant_id)->where('is_active', true)->exists();
        $media = $this->media((int) $listing->id);
        $effective = ! $available ? 'unavailable' : (
            $listing->status === 'published' && $listing->publication_expires_at && now()->gte($listing->publication_expires_at)
                ? 'expired' : ($listing->status === 'published' && $media === [] ? 'unavailable_media' : (
                    $listing->status === 'published' && (! $listing->consent_at || ! $listing->published_at || $listing->archived_at) ? 'unavailable' : $listing->status))
        );
        return [
            'effective_status' => $effective,
            'vehicle_available' => (bool) $available,
            'id' => (int) $listing->id,
            'public_id' => (string) $listing->public_id,
            'repasse_case_id' => (int) $listing->repasse_case_id,
            'title' => (string) $listing->title,
            'description' => $listing->description,
            'seller_display_name' => (string) $listing->seller_display_name,
            'city' => $listing->city,
            'state' => $listing->state,
            'asking_price_cents' => $listing->asking_price_cents === null ? null : (int) $listing->asking_price_cents,
            'is_negotiable' => (bool) $listing->is_negotiable,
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
