<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\MarketplaceListingService;
use App\Services\MarketplaceCommercialAccess;
use App\Services\CollaborationAccess;
use App\Services\MediaStorage;
use App\Support\TenantDB;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Intervention\Image\ImageManager;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class MarketplaceController extends Controller
{
    public function __construct(
        private readonly MarketplaceListingService $marketplace,
        private readonly MediaStorage $media,
    ) {}

    public function favorites(Request $request, CollaborationAccess $access): JsonResponse
    {
        $actor = $access->actor($request);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:10000']]);
        $page = DB::table('marketplace_favorites as f')->join('marketplace_listings as l', 'l.id', '=', 'f.listing_id')
            ->where('f.user_id', $actor->id)->orderByDesc('f.id')->paginate(20, ['l.public_id', 'f.created_at']);
        $ids = $page->getCollection()->pluck('public_id');
        $public = $this->publicQuery()->whereIn('l.public_id', $ids)->get()->keyBy('public_id');
        $page->getCollection()->transform(function ($row) use ($public): array {
            $listing = $public->get($row->public_id);
            return ['public_id' => $row->public_id, 'available' => $listing !== null,
                'listing' => $listing ? $this->publicPayload($listing) : null, 'favorited_at' => $row->created_at];
        });
        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    public function favoriteStatus(Request $request, string $publicId, CollaborationAccess $access): JsonResponse
    {
        $actor = $access->actor($request);
        $found = DB::table('marketplace_favorites as f')->join('marketplace_listings as l', 'l.id', '=', 'f.listing_id')
            ->where('f.user_id', $actor->id)->where('l.public_id', $publicId)->exists();
        return response()->json(['data' => ['favorite' => $found]])->header('Cache-Control', 'no-store, private');
    }

    public function addFavorite(Request $request, string $publicId, CollaborationAccess $access): JsonResponse
    {
        $actor = $access->actor($request);
        DB::transaction(function () use ($actor, $publicId): void {
            $listing = DB::table('marketplace_listings')->where('public_id', $publicId)->lockForUpdate()->first();
            abort_unless($listing && $this->publicQuery()->where('l.id', $listing->id)->exists(), 404);
            DB::table('marketplace_favorites')->insertOrIgnore(['user_id' => $actor->id, 'listing_id' => $listing->id, 'created_at' => now()]);
        }, 3);
        return response()->json(['data' => ['favorite' => true]])->header('Cache-Control', 'no-store, private');
    }

    public function removeFavorite(Request $request, string $publicId, CollaborationAccess $access): JsonResponse
    {
        $actor = $access->actor($request);
        DB::table('marketplace_favorites')->where('user_id', $actor->id)
            ->whereIn('listing_id', DB::table('marketplace_listings')->where('public_id', $publicId)->select('id'))->delete();
        return response()->json(['data' => ['favorite' => false]])->header('Cache-Control', 'no-store, private');
    }

    public function interest(Request $request, string $publicId, CollaborationAccess $access, MarketplaceCommercialAccess $commercial): JsonResponse
    {
        MarketplaceListingService::rejectUnknown($request, []);
        $actor = $access->actor($request);
        $result = DB::transaction(function () use ($actor, $request, $publicId, $access, $commercial): array {
            DB::table('users')->where('id', $actor->id)->lockForUpdate()->firstOrFail();
            $access->actor($request);
            $listing = DB::table('marketplace_listings')->where('public_id', $publicId)->lockForUpdate()->first();
            abort_unless($listing && $this->publicQuery()->where('l.id', $listing->id)->exists(), 404);
            $recipient = $commercial->activeRecipient($listing);
            abort_unless($recipient, 409, 'Anunciante indisponível.');
            abort_if((int) $recipient->id === (int) $actor->id || (int) $listing->tenant_id === (int) $actor->tenant_id, 422, 'Não é possível negociar anúncio da própria empresa.');
            $existing = DB::table('marketplace_contacts')->where('listing_id', $listing->id)
                ->where('buyer_user_id', $actor->id)->where('seller_user_id', $recipient->id)->first();
            if ($existing) {
                // Repetir interesse não restaura membership revogado.
                $access->activeMember($request, (int) $existing->conversation_id);
                return $commercial->payload($existing, $actor) + ['created' => false];
            }
            abort_if(DB::table('marketplace_contacts')->where('buyer_user_id', $actor->id)
                ->where('created_at', '>=', now()->subDay())->count() >= 20, 429, 'Limite diário de novos contatos atingido.');
            $chat = DB::table('collab_conversations')->insertGetId([
                'kind' => 'marketplace', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $id = DB::table('marketplace_contacts')->insertGetId([
                'listing_id' => $listing->id, 'conversation_id' => $chat,
                'buyer_user_id' => $actor->id, 'buyer_tenant_id' => $actor->tenant_id,
                'seller_user_id' => $recipient->id, 'seller_tenant_id' => $listing->tenant_id,
                'listing_title' => $listing->title, 'created_at' => now(),
            ]);
            $access->conversationMember($chat, $actor->id);
            $access->conversationMember($chat, $recipient->id);
            $label = match ((string) ($listing->listing_type ?? 'vehicle')) {
                'part' => 'nesta peça',
                'accessory' => 'neste acessório',
                'service' => 'neste serviço',
                default => 'neste veículo',
            };
            // A ação explícita inicia a conversa com uma mensagem neutra.
            $message = DB::table('collab_messages')->insertGetId([
                'conversation_id' => $chat, 'sender_id' => $actor->id,
                'body' => 'Olá! Tenho interesse '.$label.'.', 'request_key' => (string) Str::uuid(), 'created_at' => now(),
            ]);
            $access->notify((int) $recipient->id, 'new_message', ['chat_id' => $chat, 'message_id' => $message]);
            return $commercial->payload(DB::table('marketplace_contacts')->where('id', $id)->first(), $actor) + ['created' => true];
        }, 3);
        return response()->json(['data' => $result], $result['created'] ? 201 : 200)->header('Cache-Control', 'no-store, private');
    }

    public function contacts(Request $request, CollaborationAccess $access, MarketplaceCommercialAccess $commercial): JsonResponse
    {
        $actor = $access->actor($request);
        $params = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'role' => ['sometimes', Rule::in(['buyer', 'seller'])], 'public_id' => ['sometimes', 'uuid']]);
        $query = DB::table('marketplace_contacts as mc')->join('marketplace_listings as l', 'l.id', '=', 'mc.listing_id')
            ->whereExists(function (Builder $members) use ($actor): void {
                $members->selectRaw('1')->from('collab_conversation_members as member')
                    ->whereColumn('member.conversation_id', 'mc.conversation_id')
                    ->where('member.user_id', $actor->id)->whereNull('member.removed_at');
            });
        $role = $params['role'] ?? null;
        $query->where(function (Builder $q) use ($actor, $role): void {
            if ($role !== 'seller') {
                $q->orWhere(fn (Builder $b) => $b->where('mc.buyer_user_id', $actor->id)->where('mc.buyer_tenant_id', $actor->tenant_id));
            }
            if ($role !== 'buyer') {
                $q->orWhere(fn (Builder $b) => $b->where('mc.seller_user_id', $actor->id)->where('mc.seller_tenant_id', $actor->tenant_id));
            }
        });
        if (isset($params['public_id'])) {
            $query->where('l.public_id', $params['public_id']);
        }
        $page = $query->orderByDesc('mc.id')->paginate(20, ['mc.*']);
        $page->getCollection()->transform(function ($contact) use ($actor, $commercial, $access, $request): array {
            $member = $access->activeMember($request, (int) $contact->conversation_id);
            $unread = DB::table('collab_messages')->where('conversation_id', $contact->conversation_id)
                ->where('id', '>', max((int) $member->last_read_message_id, (int) $member->joined_after_message_id))
                ->where('sender_id', '<>', $actor->id)->count();
            return $commercial->payload($contact, $actor) + ['unread' => $unread];
        });
        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    public function contact(Request $request, int $conversation, CollaborationAccess $access, MarketplaceCommercialAccess $commercial): JsonResponse
    {
        $actor = $access->actor($request);
        $access->activeMember($request, $conversation);
        return response()->json(['data' => $commercial->payload($commercial->contact($conversation, $actor), $actor)])
            ->header('Cache-Control', 'no-store, private');
    }

    public function blockContact(Request $request, int $conversation, CollaborationAccess $access, MarketplaceCommercialAccess $commercial): JsonResponse
    {
        MarketplaceListingService::rejectUnknown($request, ['blocked']);
        $params = $request->validate(['blocked' => ['required', 'boolean']]);
        $actor = $access->actor($request);
        $contact = DB::transaction(function () use ($request, $actor, $conversation, $params, $access, $commercial): object {
            DB::table('collab_conversations')->where('id', $conversation)->lockForUpdate()->firstOrFail();
            $access->activeMember($request, $conversation);
            $contact = $commercial->contact($conversation, $actor);
            $field = (int) $contact->buyer_user_id === (int) $actor->id ? 'buyer_blocked_at' : 'seller_blocked_at';
            DB::table('marketplace_contacts')->where('id', $contact->id)->update([$field => $params['blocked'] ? now() : null]);
            return $commercial->contact($conversation, $actor);
        }, 3);
        return response()->json(['data' => $commercial->payload($contact, $actor)])->header('Cache-Control', 'no-store, private');
    }

    public function reportContact(Request $request, int $conversation, CollaborationAccess $access, MarketplaceCommercialAccess $commercial): JsonResponse
    {
        MarketplaceListingService::rejectUnknown($request, ['category', 'details']);
        $data = $request->validate([
            'category' => ['required', Rule::in(['spam', 'fraud', 'harassment', 'privacy', 'other'])],
            'details' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        $actor = $access->actor($request);
        $id = DB::transaction(function () use ($request, $actor, $conversation, $access, $commercial, $data): int {
            DB::table('collab_conversations')->where('id', $conversation)->lockForUpdate()->firstOrFail();
            $access->activeMember($request, $conversation);
            $contact = $commercial->contact($conversation, $actor);
            $existing = DB::table('marketplace_contact_reports')->where('contact_id', $contact->id)->where('reporter_user_id', $actor->id)->first();
            if ($existing) {
                return (int) $existing->id;
            }
            return DB::table('marketplace_contact_reports')->insertGetId([
                'contact_id' => $contact->id, 'reporter_user_id' => $actor->id, 'category' => $data['category'],
                'details' => trim((string) ($data['details'] ?? '')) ?: null,
                'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 3);
        return response()->json(['data' => ['id' => $id, 'received' => true]])->header('Cache-Control', 'no-store, private');
    }

    public function metrics(Request $request, int $listing, CollaborationAccess $access): JsonResponse
    {
        $access->actor($request);
        $row = $this->marketplace->listing($listing);
        return response()->json(['data' => [
            'detail_views' => (int) $row->detail_views,
            'favorites' => DB::table('marketplace_favorites')->where('listing_id', $listing)->count(),
            'contacts' => DB::table('marketplace_contacts')->where('listing_id', $listing)->count(),
            'published_at' => $row->published_at,
        ]])->header('Cache-Control', 'no-store, private');
    }

    public function publicIndex(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'listing_type' => ['sometimes', Rule::in(MarketplaceListingService::LISTING_TYPES)],
            'vehicle_type' => ['sometimes', Rule::in(['cars', 'motorcycles', 'trucks'])],
            'brand' => ['sometimes', 'nullable', 'string', 'max:100'],
            'model' => ['sometimes', 'nullable', 'string', 'max:120'],
            'category' => ['sometimes', 'nullable', 'string', 'max:80'],
            'item_condition' => ['sometimes', Rule::in(MarketplaceListingService::CONDITIONS)],
            'part_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'min_price_cents' => ['sometimes', 'integer', 'min:1', 'max:999999999999'],
            'max_price_cents' => ['sometimes', 'integer', 'min:1', 'max:999999999999'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'min_year' => ['sometimes', 'integer', 'min:1886', 'max:2100'],
            'max_year' => ['sometimes', 'integer', 'min:1886', 'max:2100'],
            'state' => ['sometimes', 'string', 'size:2', 'alpha:ascii'],
            'city' => ['sometimes', 'string', 'max:100'],
            'sort' => ['sometimes', Rule::in(['latest', 'price_asc', 'price_desc'])],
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
                    ->orWhere('l.item_brand', 'like', '%'.$escaped.'%')
                    ->orWhere('l.item_model', 'like', '%'.$escaped.'%')
                    ->orWhere('l.part_number', 'like', '%'.$escaped.'%')
                    ->orWhere('l.oem_code', 'like', '%'.$escaped.'%')
                    ->orWhere('l.category', 'like', '%'.$escaped.'%')
                    ->orWhere('l.city', 'like', '%'.$escaped.'%');
            });
        }
        if (! empty($filters['listing_type'])) {
            $query->where('l.listing_type', $filters['listing_type']);
        }
        if (! empty($filters['vehicle_type'])) {
            $query->where('c.vehicle_type', $filters['vehicle_type']);
        }
        foreach (['brand', 'model'] as $field) {
            if (trim((string) ($filters[$field] ?? '')) !== '') {
                $value = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $filters[$field]));
                $query->where(function (Builder $q) use ($field, $value): void {
                    $q->where('c.'.$field, 'like', '%'.$value.'%')
                        ->orWhere('l.item_'.($field === 'brand' ? 'brand' : 'model'), 'like', '%'.$value.'%');
                });
            }
        }
        foreach (['category', 'item_condition', 'part_number'] as $field) {
            if (trim((string) ($filters[$field] ?? '')) !== '') {
                $value = $field === 'item_condition'
                    ? trim((string) $filters[$field])
                    : '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $filters[$field])).'%';
                $query->where('l.'.$field, $field === 'item_condition' ? '=' : 'like', $value);
            }
        }
        if (isset($filters['min_price_cents'])) {
            $query->where('l.asking_price_cents', '>=', $filters['min_price_cents']);
        }
        if (isset($filters['max_price_cents'])) {
            $query->where('l.asking_price_cents', '<=', $filters['max_price_cents']);
        }

        if (isset($filters['min_year'], $filters['max_year']) && $filters['min_year'] > $filters['max_year']) {
            throw ValidationException::withMessages(['max_year' => 'Ano máximo inferior ao mínimo.']);
        }
        foreach (['min_year' => '>=', 'max_year' => '<='] as $key => $operator) {
            if (isset($filters[$key])) {
                $query->where('c.model_year', $operator, $filters[$key]);
            }
        }
        if (isset($filters['state'])) {
            $query->where('l.state', strtoupper($filters['state']));
        }
        if (isset($filters['city'])) {
            $query->where('l.city', trim($filters['city']));
        }
        if (in_array($filters['sort'] ?? 'latest', ['price_asc', 'price_desc'], true)) {
            $query->orderByRaw('CASE WHEN l.asking_price_cents IS NULL THEN 1 ELSE 0 END')
                ->orderBy('l.asking_price_cents', $filters['sort'] === 'price_asc' ? 'asc' : 'desc');
        }
        $page = $query->orderByDesc('l.published_at')->orderByDesc('l.id')->paginate(18);
        $page->getCollection()->transform(fn (object $row): array => $this->publicPayload($row));

        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    public function filterOptions(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'listing_type' => ['sometimes', Rule::in(MarketplaceListingService::LISTING_TYPES)],
            'vehicle_type' => ['sometimes', Rule::in(['cars', 'motorcycles', 'trucks'])],
        ]);
        $query = $this->publicQuery();
        if (isset($filters['listing_type'])) {
            $query->where('l.listing_type', $filters['listing_type']);
        }
        if (isset($filters['vehicle_type'])) {
            $query->where('c.vehicle_type', $filters['vehicle_type']);
        }
        $options = [
            'listing_types' => MarketplaceListingService::LISTING_TYPES,
            'vehicle_types' => ['cars', 'motorcycles', 'trucks'],
        ];
        foreach (['states' => 'l.state', 'cities' => 'l.city', 'categories' => 'l.category', 'conditions' => 'l.item_condition'] as $key => $column) {
            $options[$key] = (clone $query)->select($column)->whereNotNull($column)
                ->where($column, '<>', '')->distinct()->orderBy($column)->limit(100)->pluck($column);
        }
        foreach (['brands' => ['c.brand', 'l.item_brand'], 'models' => ['c.model', 'l.item_model']] as $key => $columns) {
            $options[$key] = (clone $query)->selectRaw('COALESCE('.$columns[0].', '.$columns[1].') as value')
                ->where(function (Builder $q) use ($columns): void {
                    $q->whereNotNull($columns[0])->where($columns[0], '<>', '')
                        ->orWhere(fn (Builder $item) => $item->whereNotNull($columns[1])->where($columns[1], '<>', ''));
                })->distinct()->orderBy('value')->limit(100)->pluck('value');
        }
        $options['years'] = (clone $query)->select('c.model_year')->whereNotNull('c.model_year')
            ->distinct()->orderByDesc('c.model_year')->limit(100)->pluck('c.model_year');
        return response()->json(['data' => $options])->header('Cache-Control', 'no-store, private');
    }

    public function publicShow(string $publicId): JsonResponse
    {
        $row = $this->publicQuery()->where('l.public_id', $publicId)->first();
        abort_unless($row, 404);
        // Total de aberturas do detalhe; sem IP, cookies ou identificação de visitantes.
        DB::table('marketplace_listings')->where('id', $row->id)->increment('detail_views');

        return response()->json(['data' => $this->publicPayload($row, true)])
            ->header('Cache-Control', 'no-store, private');
    }

    public function publicMedia(string $publicId, int $media): StreamedResponse
    {
        $listing = $this->publicQuery()->where('l.public_id', $publicId)->first();
        abort_unless($listing, 404);

        $file = DB::table('marketplace_listing_media as lm')
            ->join('marketplace_listings as l', 'l.id', '=', 'lm.marketplace_listing_id')
            ->leftJoin('repasse_case_evidence as e', function ($join): void {
                $join->on('e.id', '=', 'lm.evidence_id')
                    ->on('e.tenant_id', '=', 'l.tenant_id');
            })
            ->where('l.id', $listing->id)->whereColumn('lm.tenant_id', 'l.tenant_id')
            ->whereIn('l.id', $this->publicQuery()->select('l.id')->where('l.public_id', $publicId))
            ->where('lm.id', $media)
            ->where(function (Builder $mediaQuery): void {
                $mediaQuery->where(function (Builder $direct): void {
                    $direct->whereNotNull('lm.storage_path')->whereIn('lm.mime', MarketplaceListingService::PHOTO_MIMES);
                })->orWhere(function (Builder $evidence): void {
                    $evidence->whereNotNull('lm.evidence_id')
                        ->whereColumn('e.repasse_case_id', 'l.repasse_case_id')
                        ->whereNull('e.archived_at')->where('e.document_type', 'foto_veiculo')
                        ->whereIn('e.mime', MarketplaceListingService::PHOTO_MIMES);
                });
            })
            ->first([
                DB::raw('COALESCE(lm.storage_path, e.storage_path) as storage_path'),
                DB::raw('COALESCE(lm.mime, e.mime) as mime'),
            ]);
        abort_unless($file && $this->media->exists($file->storage_path), 404);

        return $this->media->response($file->storage_path, [
            'Content-Type' => $file->mime,
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function candidates(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'vehicle_type' => ['sometimes', Rule::in(['cars', 'motorcycles', 'trucks'])],
            'availability' => ['sometimes', Rule::in(['all', 'available', 'listed'])],
            'sort' => ['sometimes', Rule::in(['recent', 'oldest', 'name'])],
        ]);
        DB::transaction(fn () => $this->marketplace->guardWrite($request->user('api')));
        $page = TenantDB::table('repasse_cases as c')
            ->leftJoin('marketplace_listings as l', function ($join): void {
                $join->on('l.repasse_case_id', '=', 'c.id')
                    ->on('l.tenant_id', '=', 'c.tenant_id')
                    ->whereNull('l.archived_at')
                    ->where('l.listing_type', 'vehicle');
            })
            ->where('c.status', 'draft')->whereNull('c.sold_on')->whereNull('c.admin_deleted_at')
            ->select([
                'c.id', 'c.title', 'c.brand', 'c.model', 'c.model_year', 'c.vehicle_type',
                'c.vehicle_version', 'c.plate', 'c.operational_status', 'c.created_at',
                'l.id as listing_id',
            ])
            ->selectSub(
                TenantDB::table('repasse_case_evidence as e')
                    ->whereColumn('e.repasse_case_id', 'c.id')
                    ->whereColumn('e.tenant_id', 'c.tenant_id')
                    ->whereNull('e.archived_at')
                    ->where('e.mime', 'like', 'image/%')
                    ->where(function (Builder $image): void {
                        $image->where('e.document_type', 'foto_veiculo')->orWhereNull('e.document_type');
                    })
                    ->orderByDesc('e.is_cover')->orderByDesc('e.id')->select('e.id')->limit(1),
                'image_document_id'
            );
        $term = trim((string) ($filters['search'] ?? ''));
        if ($term !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
            $page->where(function (Builder $search) use ($escaped, $term): void {
                $search->where('c.title', 'like', '%'.$escaped.'%')
                    ->orWhere('c.brand', 'like', '%'.$escaped.'%')
                    ->orWhere('c.model', 'like', '%'.$escaped.'%')
                    ->orWhere('c.vehicle_version', 'like', '%'.$escaped.'%')
                    ->orWhere('c.plate', 'like', '%'.$escaped.'%')
                    ->orWhere('c.model_year', $term);
            });
        }
        if (isset($filters['vehicle_type'])) {
            $page->where('c.vehicle_type', $filters['vehicle_type']);
        }
        if (($filters['availability'] ?? 'all') === 'available') {
            $page->whereNull('l.id');
        } elseif (($filters['availability'] ?? 'all') === 'listed') {
            $page->whereNotNull('l.id');
        }
        if (($filters['sort'] ?? 'recent') === 'name') {
            $page->orderBy('c.brand')->orderBy('c.model')->orderByDesc('c.id');
        } elseif (($filters['sort'] ?? 'recent') === 'oldest') {
            $page->orderBy('c.id');
        } else {
            $page->orderByDesc('c.id');
        }
        $page = $page->paginate(20);
        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    public function sources(Request $request): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:10000']]);
        DB::transaction(fn () => $this->marketplace->guardWrite($request->user('api')));
        $page = TenantDB::table('repasse_cases as c')
            ->leftJoin('marketplace_listings as l', function ($join): void {
                $join->on('l.repasse_case_id', '=', 'c.id')->on('l.tenant_id', '=', 'c.tenant_id')
                    ->where('l.listing_type', 'vehicle');
            })
            ->whereNull('c.admin_deleted_at')
            ->orderByDesc('c.id')
            ->paginate(30, [
                'c.id', 'c.brand', 'c.model', 'c.model_year', 'c.vehicle_type',
                'c.vehicle_version as version', 'c.status', 'c.sold_on',
                'l.id as vehicle_listing_id',
            ]);

        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    public function candidate(Request $request, int $case): JsonResponse
    {
        DB::transaction(fn () => $this->marketplace->guardWrite($request->user('api')));
        $vehicle = $this->marketplace->writableCase($case);
        return response()->json(['data' => [
            'id' => (int) $vehicle->id, 'brand' => $vehicle->brand,
            'model' => $vehicle->model, 'model_year' => $vehicle->model_year,
            'vehicle_type' => $vehicle->vehicle_type, 'version' => $vehicle->vehicle_version,
        ]])->header('Cache-Control', 'no-store, private');
    }

    public function candidatePhotos(Request $request, int $case): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:10000']]);
        DB::transaction(fn () => $this->marketplace->guardWrite($request->user('api')));
        $this->marketplace->writableCase($case);
        $page = TenantDB::table('repasse_case_evidence')->where('repasse_case_id', $case)
            ->whereNull('archived_at')->where('document_type', 'foto_veiculo')
            ->whereIn('mime', MarketplaceListingService::PHOTO_MIMES)
            ->orderByDesc('is_cover')->orderByDesc('id')
            ->paginate(30, ['id', 'original_name', 'mime']);
        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    public function mine(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(['all', ...MarketplaceListingService::STATUSES])],
            'listing_type' => ['sometimes', Rule::in(MarketplaceListingService::LISTING_TYPES)],
            'repasse_case_id' => ['sometimes', 'integer', 'min:1'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'sort' => ['sometimes', Rule::in(['recent', 'oldest', 'name'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $query = TenantDB::table('marketplace_listings as l')
            ->leftJoin('repasse_cases as c', function ($join): void {
                $join->on('c.id', '=', 'l.repasse_case_id')
                    ->on('c.tenant_id', '=', 'l.tenant_id');
            })
            ->select([
                'l.id', 'l.public_id', 'l.tenant_id', 'l.archived_at', 'l.repasse_case_id', 'l.listing_type', 'l.title', 'l.description',
                'l.seller_display_name', 'l.city', 'l.state', 'l.asking_price_cents',
                'l.is_negotiable', 'l.price_type', 'l.category', 'l.item_condition', 'l.item_brand', 'l.item_model',
                'l.part_number', 'l.oem_code', 'l.quantity', 'l.origin_type', 'l.metadata', 'l.availability_status',
                'l.status', 'l.consent_at', 'l.submitted_at',
                'l.reviewed_at', 'l.review_reason', 'l.published_at',
                'l.publication_expires_at', 'l.created_at', 'l.updated_at',
                'c.brand as vehicle_brand', 'c.model as vehicle_model',
                'c.vehicle_type', 'c.vehicle_version', 'c.model_year', 'c.plate',
            ]);
        if (($filters['status'] ?? 'all') !== 'all') {
            $query->where('l.status', $filters['status']);
        }

        if (isset($filters['repasse_case_id'])) {
            $query->where('l.repasse_case_id', $filters['repasse_case_id']);
        }
        if (isset($filters['listing_type'])) {
            $query->where('l.listing_type', $filters['listing_type']);
        }
        $term = trim((string) ($filters['search'] ?? ''));
        if ($term !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
            $query->where(function (Builder $search) use ($escaped): void {
                $search->where('l.title', 'like', '%'.$escaped.'%')
                    ->orWhere('l.description', 'like', '%'.$escaped.'%')
                    ->orWhere('c.brand', 'like', '%'.$escaped.'%')
                    ->orWhere('c.model', 'like', '%'.$escaped.'%')
                    ->orWhere('c.vehicle_version', 'like', '%'.$escaped.'%')
                    ->orWhere('l.item_brand', 'like', '%'.$escaped.'%')
                    ->orWhere('l.item_model', 'like', '%'.$escaped.'%')
                    ->orWhere('l.part_number', 'like', '%'.$escaped.'%')
                    ->orWhere('l.category', 'like', '%'.$escaped.'%')
                    ->orWhere('l.city', 'like', '%'.$escaped.'%');
            });
        }
        if (($filters['sort'] ?? 'recent') === 'name') {
            $query->orderBy('l.title')->orderByDesc('l.id');
        } elseif (($filters['sort'] ?? 'recent') === 'oldest') {
            $query->orderBy('l.updated_at')->orderBy('l.id');
        } else {
            $query->orderByDesc('l.updated_at')->orderByDesc('l.id');
        }
        $page = $query->paginate(20);
        $page->getCollection()->transform(fn (object $row): array => $this->privatePayloadWithVehicle($row));

        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): JsonResponse
    {
        MarketplaceListingService::rejectUnknown($request, [
            'listing_type', 'repasse_case_id', 'title', 'description', 'seller_display_name',
            'city', 'state', 'asking_price_cents', 'is_negotiable', 'price_type',
            'category', 'item_condition', 'item_brand', 'item_model', 'part_number',
            'oem_code', 'quantity', 'origin_type', 'metadata', 'availability_status',
        ]);
        $data = $request->validate([
            'listing_type' => ['sometimes', Rule::in(MarketplaceListingService::LISTING_TYPES)],
            'repasse_case_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'title' => ['required', 'string', 'min:2', 'max:180'],
            'description' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'seller_display_name' => ['required', 'string', 'min:2', 'max:180'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'state' => ['sometimes', 'nullable', 'regex:/^[A-Za-z]{2}$/'],
            'asking_price_cents' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:999999999999'],
            'is_negotiable' => ['sometimes', 'boolean'],
            'price_type' => ['sometimes', Rule::in(MarketplaceListingService::PRICE_TYPES)],
            'category' => ['sometimes', 'nullable', 'string', 'min:2', 'max:80'],
            'item_condition' => ['sometimes', 'nullable', Rule::in(MarketplaceListingService::CONDITIONS)],
            'item_brand' => ['sometimes', 'nullable', 'string', 'max:100'],
            'item_model' => ['sometimes', 'nullable', 'string', 'max:120'],
            'part_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'oem_code' => ['sometimes', 'nullable', 'string', 'max:100'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'origin_type' => ['sometimes', 'nullable', Rule::in(['linked_vehicle', 'own_stock', 'supplier', 'self_declared'])],
            'metadata' => ['sometimes', 'array', 'max:30'],
            'availability_status' => ['sometimes', Rule::in(MarketplaceListingService::AVAILABILITY_STATUSES)],
        ]);
        $actor = $request->user('api');

        $id = DB::transaction(function () use ($request, $actor, $data): int {
            $this->marketplace->guardWrite($actor);
            $type = (string) ($data['listing_type'] ?? 'vehicle');
            $caseId = isset($data['repasse_case_id']) && $data['repasse_case_id'] !== null
                ? (int) $data['repasse_case_id'] : null;
            if ($type === 'vehicle') {
                if ($caseId === null) {
                    throw ValidationException::withMessages(['repasse_case_id' => 'Selecione o veículo que será anunciado.']);
                }
                $this->marketplace->writableCase($caseId, true);
                if (TenantDB::table('marketplace_listings')->where('repasse_case_id', $caseId)->where('listing_type', 'vehicle')->exists()) {
                    throw ValidationException::withMessages(['repasse_case_id' => 'Este veículo já possui um anúncio.']);
                }
            } elseif ($caseId !== null) {
                $this->marketplace->sourceCase($caseId, true);
            }
            $this->validateTypeData($type, $data);

            $now = now();
            $id = TenantDB::table('marketplace_listings')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'listing_type' => $type,
                'repasse_case_id' => $caseId,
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
                'price_type' => $data['price_type'] ?? (($data['asking_price_cents'] ?? null) === null ? 'quote' : 'fixed'),
                'category' => isset($data['category']) ? trim((string) $data['category']) : null,
                'item_condition' => $data['item_condition'] ?? null,
                'item_brand' => isset($data['item_brand']) ? trim((string) $data['item_brand']) : null,
                'item_model' => isset($data['item_model']) ? trim((string) $data['item_model']) : null,
                'part_number' => isset($data['part_number']) ? trim((string) $data['part_number']) : null,
                'oem_code' => isset($data['oem_code']) ? trim((string) $data['oem_code']) : null,
                'quantity' => (int) ($data['quantity'] ?? 1),
                'origin_type' => $data['origin_type'] ?? ($caseId !== null ? 'linked_vehicle' : null),
                'metadata' => isset($data['metadata']) ? json_encode($data['metadata'], JSON_THROW_ON_ERROR) : null,
                'availability_status' => $data['availability_status'] ?? 'available',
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
        $payload['vehicle'] = $row->repasse_case_id === null ? null : $this->vehiclePayload($row->repasse_case_id);
        $payload['source_vehicle'] = $row->repasse_case_id === null ? null : $payload['vehicle'];

        return response()->json(['data' => $payload])->header('Cache-Control', 'no-store, private');
    }

    public function update(Request $request, int $listing): JsonResponse
    {
        MarketplaceListingService::rejectUnknown($request, [
            'repasse_case_id', 'title', 'description', 'seller_display_name', 'city', 'state',
            'asking_price_cents', 'is_negotiable', 'price_type', 'category', 'item_condition',
            'item_brand', 'item_model', 'part_number', 'oem_code', 'quantity', 'origin_type',
            'metadata', 'availability_status',
        ]);
        $data = $request->validate([
            'repasse_case_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'title' => ['sometimes', 'required', 'string', 'min:2', 'max:180'],
            'description' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'seller_display_name' => ['sometimes', 'required', 'string', 'min:2', 'max:180'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'state' => ['sometimes', 'nullable', 'regex:/^[A-Za-z]{2}$/'],
            'asking_price_cents' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:999999999999'],
            'is_negotiable' => ['sometimes', 'boolean'],
            'price_type' => ['sometimes', Rule::in(MarketplaceListingService::PRICE_TYPES)],
            'category' => ['sometimes', 'nullable', 'string', 'min:2', 'max:80'],
            'item_condition' => ['sometimes', 'nullable', Rule::in(MarketplaceListingService::CONDITIONS)],
            'item_brand' => ['sometimes', 'nullable', 'string', 'max:100'],
            'item_model' => ['sometimes', 'nullable', 'string', 'max:120'],
            'part_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'oem_code' => ['sometimes', 'nullable', 'string', 'max:100'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'origin_type' => ['sometimes', 'nullable', Rule::in(['linked_vehicle', 'own_stock', 'supplier', 'self_declared'])],
            'metadata' => ['sometimes', 'array', 'max:30'],
            'availability_status' => ['sometimes', Rule::in(MarketplaceListingService::AVAILABILITY_STATUSES)],
        ]);
        if ($data === []) {
            throw ValidationException::withMessages(['listing' => 'Informe ao menos um campo para alterar.']);
        }
        $actor = $request->user('api');

        DB::transaction(function () use ($request, $actor, $listing, $data): void {
            $this->marketplace->guardWrite($actor);
            $row = $this->marketplace->listing($listing, true);
            $this->marketplace->editable($row);
            $nextCaseId = array_key_exists('repasse_case_id', $data)
                ? ($data['repasse_case_id'] === null ? null : (int) $data['repasse_case_id'])
                : ($row->repasse_case_id === null ? null : (int) $row->repasse_case_id);
            if ($row->listing_type === 'vehicle') {
                $this->marketplace->writableCase($nextCaseId ?? 0, true);
            } elseif ($nextCaseId !== null) {
                $this->marketplace->sourceCase($nextCaseId, true);
            }
            $this->validateTypeData((string) ($row->listing_type ?? 'vehicle'), $data, $row);

            $updates = ['updated_by' => $actor->getAuthIdentifier(), 'updated_at' => now()];
            if (array_key_exists('repasse_case_id', $data) && $row->listing_type !== 'vehicle') {
                $updates['repasse_case_id'] = $nextCaseId;
            }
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
            if (array_key_exists('asking_price_cents', $data) && $data['asking_price_cents'] === null
                && ! array_key_exists('price_type', $data)) {
                $updates['price_type'] = 'quote';
            }
            foreach (['price_type', 'item_condition', 'quantity', 'availability_status'] as $field) {
                if (array_key_exists($field, $data)) {
                    $updates[$field] = $data[$field];
                }
            }
            foreach (['category', 'item_brand', 'item_model', 'part_number', 'oem_code', 'origin_type'] as $field) {
                if (array_key_exists($field, $data)) {
                    $updates[$field] = $data[$field] === null ? null : trim((string) $data[$field]);
                }
            }
            if (array_key_exists('metadata', $data)) {
                $updates['metadata'] = json_encode($data['metadata'], JSON_THROW_ON_ERROR);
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
            $this->assertMediaSource($row, true);
            $evidence = TenantDB::table('repasse_case_evidence')
                ->where('id', $data['evidence_id'])
                ->where('repasse_case_id', $row->repasse_case_id)
                ->whereNull('archived_at')
                ->where('document_type', 'foto_veiculo')->whereIn('mime', MarketplaceListingService::PHOTO_MIMES)->lockForUpdate()
                ->first();
            abort_unless($evidence, 404);
            if (TenantDB::table('marketplace_listing_media')
                ->where('marketplace_listing_id', $listing)
                ->where('evidence_id', $evidence->id)->exists()) {
                return;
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
            $this->marketplace->normalizeCover($listing);
            $this->marketplace->event($listing, $request, 'media_attached', $row->status, $row->status);
        }, 3);

        return response()->json(['data' => $this->marketplace->privatePayload(
            $this->marketplace->listing($listing)
        )])->header('Cache-Control', 'no-store, private');
    }

    public function uploadMedia(Request $request, int $listing): JsonResponse
    {
        MarketplaceListingService::rejectUnknown($request, ['file', 'is_cover', 'display_order']);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:10240', 'mimes:jpg,jpeg,png,webp'],
            'is_cover' => ['sometimes', 'boolean'],
            'display_order' => ['sometimes', 'integer', 'min:0', 'max:999'],
        ]);
        $actor = $request->user('api');
        $file = $data['file'];
        $original = mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', basename(str_replace('\\', '/', $file->getClientOriginalName())))), 0, 180);
        if ($original === '') {
            $original = 'imagem-do-anuncio';
        }
        try {
            $contents = (string) ImageManager::gd()->read($file->getRealPath())
                ->scaleDown(width: 1920, height: 1920)->toWebp(quality: 82);
        } catch (Throwable) {
            throw ValidationException::withMessages(['file' => 'Não foi possível processar a imagem enviada.']);
        }
        $path = 'marketplace/'.$listing.'/'.Str::uuid().'.webp';
        try {
            $result = DB::transaction(function () use ($request, $actor, $listing, $data, $contents, $original, $path): array {
                $this->marketplace->guardWrite($actor);
                $row = $this->marketplace->listing($listing, true);
                $this->marketplace->editable($row);
                if ($row->listing_type === 'vehicle') {
                    throw ValidationException::withMessages([
                        'file' => 'Fotos de veículos devem ser autorizadas pela galeria do veículo.',
                    ]);
                }
                $this->media->put($path, $contents);
                $isCover = (bool) ($data['is_cover'] ?? false);
                if ($isCover) {
                    TenantDB::table('marketplace_listing_media')->where('marketplace_listing_id', $listing)->update(['is_cover' => false]);
                }
                $hasCover = TenantDB::table('marketplace_listing_media')
                    ->where('marketplace_listing_id', $listing)->where('is_cover', true)->exists();
                TenantDB::table('marketplace_listing_media')->insertGetId([
                    'marketplace_listing_id' => $listing,
                    'evidence_id' => null,
                    'storage_path' => $path,
                    'original_name' => pathinfo($original, PATHINFO_FILENAME).'.webp',
                    'mime' => 'image/webp',
                    'size_bytes' => strlen($contents),
                    'display_order' => (int) ($data['display_order'] ?? 0),
                    'is_cover' => $isCover || ! $hasCover,
                    'created_by' => $actor->getAuthIdentifier(),
                    'created_at' => now(),
                ]);
                $this->marketplace->normalizeCover($listing);
                $this->marketplace->event($listing, $request, 'media_uploaded', $row->status, $row->status);

                return $this->marketplace->privatePayload($this->marketplace->listing($listing));
            }, 3);
        } catch (Throwable $exception) {
            $this->media->delete($path);
            throw $exception;
        }

        return response()->json(['data' => $result])->header('Cache-Control', 'no-store, private');
    }

    public function detachMedia(Request $request, int $listing, int $media): JsonResponse
    {
        $actor = $request->user('api');
        DB::transaction(function () use ($request, $actor, $listing, $media): void {
            $this->marketplace->guardWrite($actor);
            $row = $this->marketplace->listing($listing, true);
            $this->marketplace->editable($row);
            $mediaRow = $this->marketplace->mediaRow($listing, $media, true);
            abort_unless($mediaRow, 404);
            $deleted = TenantDB::table('marketplace_listing_media')
                ->where('marketplace_listing_id', $listing)->where('id', $media)->delete();
            abort_unless($deleted, 404);
            if ($mediaRow->direct_storage_path) {
                $this->media->delete($mediaRow->direct_storage_path);
            }
            $this->marketplace->normalizeCover($listing);
            $this->marketplace->event($listing, $request, 'media_detached', $row->status, $row->status);
        }, 3);

        return response()->json(['data' => $this->marketplace->privatePayload(
            $this->marketplace->listing($listing)
        )])->header('Cache-Control', 'no-store, private');
    }

    public function orderMedia(Request $request, int $listing): JsonResponse
    {
        MarketplaceListingService::rejectUnknown($request, ['media_ids', 'cover_id']);
        $data = $request->validate([
            'media_ids' => ['required', 'array', 'min:1', 'max:1000'],
            'media_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
            'cover_id' => ['required', 'integer', 'min:1'],
        ]);
        DB::transaction(function () use ($request, $listing, $data): void {
            $this->marketplace->guardWrite($request->user('api'));
            $row = $this->marketplace->listing($listing, true);
            $this->marketplace->editable($row);
            $this->assertMediaSource($row, false);
            $ids = array_map('intval', $data['media_ids']);
            $current = array_column($this->marketplace->media($listing), 'id');
            if (count($ids) !== count($current) || array_diff($ids, $current)
                || ! in_array((int) $data['cover_id'], $ids, true)) {
                throw ValidationException::withMessages(['media_ids' => 'A seleção mudou. Atualize as fotos antes de ordenar.']);
            }
            TenantDB::table('marketplace_listing_media')->where('marketplace_listing_id', $listing)->update(['is_cover' => false]);
            foreach ($ids as $order => $id) {
                TenantDB::table('marketplace_listing_media')->where('marketplace_listing_id', $listing)->where('id', $id)
                    ->update(['display_order' => $order, 'is_cover' => $id === (int) $data['cover_id']]);
            }
            $this->marketplace->event($listing, $request, 'media_reordered', $row->status, $row->status);
        }, 3);
        return $this->showMine($listing);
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
            if ($row->listing_type === 'vehicle') {
                $this->marketplace->writableCase((int) $row->repasse_case_id, true);
            } elseif ($row->repasse_case_id !== null) {
                $this->marketplace->sourceCase((int) $row->repasse_case_id, true);
            }
            $this->validateTypeData((string) ($row->listing_type ?? 'vehicle'), $row);
            $this->marketplace->normalizeCover($listing);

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
            DB::table('marketplace_listings')->where('id', $listing->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->publicQuery()->where('l.id', $listing->id)->exists(), 404);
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
        return $this->marketplace->publicQuery();
    }

    public function publicPayload(object $row, bool $withMedia = false): array
    {
        $type = (string) ($row->listing_type ?? 'vehicle');
        $sourceVehicle = ($row->vehicle_brand !== null || $row->vehicle_model !== null) ? [
            'brand' => $row->vehicle_brand,
            'model' => $row->vehicle_model,
            'model_year' => $row->model_year === null ? null : (int) $row->model_year,
            'vehicle_type' => $row->vehicle_type,
            'version' => $row->vehicle_version,
        ] : null;
        $payload = [
            'public_id' => (string) $row->public_id,
            'listing_type' => $type,
            'title' => (string) $row->title,
            'description' => $row->description,
            'seller_display_name' => (string) $row->seller_display_name,
            'city' => $row->city,
            'state' => $row->state,
            'asking_price_cents' => $row->asking_price_cents === null ? null : (int) $row->asking_price_cents,
            'is_negotiable' => (bool) $row->is_negotiable,
            'price_type' => (string) ($row->price_type ?? ($row->asking_price_cents === null ? 'quote' : 'fixed')),
            'category' => $row->category,
            'item_condition' => $row->item_condition,
            'item_brand' => $row->item_brand,
            'item_model' => $row->item_model,
            'part_number' => $row->part_number,
            'oem_code' => $row->oem_code,
            'quantity' => $row->quantity === null ? 1 : (int) $row->quantity,
            'origin_type' => $row->origin_type,
            'availability_status' => (string) ($row->availability_status ?? 'available'),
            'metadata' => $this->publicMetadata($row->metadata ?? null),
            'published_at' => $row->published_at,
            'publication_expires_at' => $row->publication_expires_at,
            'vehicle' => $type === 'vehicle' ? $sourceVehicle : null,
            'source_vehicle' => $type === 'vehicle' ? null : $sourceVehicle,
        ];
        $payload['cover_url'] = $row->cover_media_id === null
            ? null : '/api/v1/marketplace/listings/'.$row->public_id.'/media/'.$row->cover_media_id;
        if ($withMedia) {
            $payload['media'] = $this->publicMediaPayload((int) $row->id, (string) $row->public_id);
        }

        return $payload;
    }

    private function publicMediaPayload(int $listingId, string $publicId): array
    {
        return DB::table('marketplace_listing_media as lm')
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
                    $direct->whereNotNull('lm.storage_path')->whereIn('lm.mime', MarketplaceListingService::PHOTO_MIMES);
                })->orWhere(function (Builder $evidence): void {
                    $evidence->whereNotNull('lm.evidence_id')
                        ->whereColumn('e.repasse_case_id', 'l.repasse_case_id')
                        ->whereNull('e.archived_at')->where('e.document_type', 'foto_veiculo')
                        ->whereIn('e.mime', MarketplaceListingService::PHOTO_MIMES);
                });
            })
            ->orderByDesc('lm.is_cover')->orderBy('lm.display_order')->orderBy('lm.id')
            ->get([
                'lm.id', 'lm.is_cover', 'lm.mime as direct_mime', 'lm.size_bytes as direct_size_bytes',
                'e.mime as evidence_mime', 'e.size_bytes as evidence_size_bytes',
            ])
            ->map(static fn (object $row, int $index): array => [
                'id' => (int) $row->id,
                'is_cover' => $index === 0,
                'mime' => (string) ($row->direct_mime ?? $row->evidence_mime),
                'size_bytes' => (int) ($row->direct_size_bytes ?? $row->evidence_size_bytes ?? 0),
                'url' => '/api/v1/marketplace/listings/'.$publicId.'/media/'.$row->id,
            ])->all();
    }

    private function privatePayloadWithVehicle(object $row): array
    {
        $payload = $this->marketplace->privatePayload($row);
        $payload['vehicle'] = $row->repasse_case_id === null ? null : [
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

    private function assertMediaSource(object $listing, bool $requireEvidence): void
    {
        if ($listing->repasse_case_id === null) {
            if ($requireEvidence) {
                throw ValidationException::withMessages([
                    'evidence_id' => 'Este anúncio não possui um veículo de origem para autorizar fotos.',
                ]);
            }

            return;
        }
        if ($listing->listing_type === 'vehicle') {
            $this->marketplace->writableCase((int) $listing->repasse_case_id, true);
        } else {
            $this->marketplace->sourceCase((int) $listing->repasse_case_id, true);
        }
    }

    private function validateTypeData(string $type, array|object $raw, ?object $existing = null): void
    {
        $value = static function (string $key) use ($raw, $existing): mixed {
            if (is_array($raw) && array_key_exists($key, $raw)) {
                return $raw[$key];
            }
            if (is_object($raw) && isset($raw->{$key})) {
                return $raw->{$key};
            }
            return $existing?->{$key};
        };
        $caseId = $value('repasse_case_id');
        if ($type === 'vehicle' && empty($caseId)) {
            throw ValidationException::withMessages(['repasse_case_id' => 'Veículos precisam estar vinculados a um veículo cadastrado.']);
        }
        if ($type !== 'vehicle' && $type !== 'service' && empty($value('category'))) {
            throw ValidationException::withMessages(['category' => 'Informe a categoria do item.']);
        }
        if (in_array($type, ['part', 'accessory'], true) && empty($value('item_condition'))) {
            throw ValidationException::withMessages(['item_condition' => 'Informe a condição do item.']);
        }
        if ($type === 'service' && empty($value('category'))) {
            throw ValidationException::withMessages(['category' => 'Informe o tipo de serviço.']);
        }
        if ($type === 'service' && ! empty($caseId)) {
            throw ValidationException::withMessages(['repasse_case_id' => 'Serviços não podem ser vinculados a um veículo.']);
        }
        if (in_array($type, ['part', 'accessory'], true)) {
            $origin = $value('origin_type');
            if ($caseId !== null && $origin !== null && $origin !== '' && $origin !== 'linked_vehicle') {
                throw ValidationException::withMessages(['origin_type' => 'Um item vinculado a veículo deve usar a origem “veículo vinculado”.']);
            }
            if ($caseId === null && $origin === 'linked_vehicle') {
                throw ValidationException::withMessages(['origin_type' => 'Selecione o veículo de origem ou escolha outra origem.']);
            }
        }
        $priceType = (string) ($value('price_type') ?? ((($value('asking_price_cents') ?? null) === null) ? 'quote' : 'fixed'));
        if (in_array($priceType, ['fixed', 'from'], true) && $value('asking_price_cents') === null) {
            throw ValidationException::withMessages(['asking_price_cents' => 'Informe o preço ou selecione “sob consulta”.']);
        }
        if ($type === 'part' && $caseId === null && ($value('origin_type') ?? null) === 'linked_vehicle') {
            throw ValidationException::withMessages(['origin_type' => 'Selecione o veículo de origem ou informe outra origem.']);
        }
    }

    /** @return array<string, mixed> */
    private function publicMetadata(mixed $raw): array
    {
        $metadata = is_array($raw) ? $raw : json_decode((string) $raw, true);
        if (! is_array($metadata)) {
            return [];
        }
        $allowed = [
            'compatibility', 'service_mode', 'service_area', 'service_radius_km',
            'appointment', 'warranty', 'installation_included', 'origin_note',
        ];

        return array_intersect_key($metadata, array_flip($allowed));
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
