<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use App\Models\User;

final class MarketplaceCommercialAccess
{
    public function __construct(private readonly MarketplaceListingService $listings) {}

    public function contact(int $conversation, object $actor): object
    {
        $contact = DB::table('marketplace_contacts')->where('conversation_id', $conversation)->first();
        abort_unless($contact && (
            ((int) $contact->buyer_user_id === (int) $actor->id && (int) $contact->buyer_tenant_id === (int) $actor->tenant_id) ||
            ((int) $contact->seller_user_id === (int) $actor->id && (int) $contact->seller_tenant_id === (int) $actor->tenant_id)
        ), 404);
        return $contact;
    }

    /** The consent author is the explicit commercial recipient, never a tenant-wide inbox. */
    public function activeRecipient(object $listing): ?object
    {
        if (! $listing->consent_by) {
            return null;
        }
        $recipient = User::withoutGlobalScope('tenant')->where('id', $listing->consent_by)
            ->where('tenant_id', $listing->tenant_id)->where('is_active', true)
            ->whereNull('privacy_closed_at')->first();
        if (! $recipient || ! WorkspaceMembershipRegistry::allowsPrimary($recipient, (int) $listing->tenant_id)) {
            return null;
        }
        // Verify the primary tenant role without switching the caller's TenantContext.
        $allowed = DB::table('role_user as ru')
            ->join('roles as r', 'r.id', '=', 'ru.role_id')
            ->join('permission_role as rp', 'rp.role_id', '=', 'r.id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('ru.user_id', $recipient->id)->where('r.tenant_id', $listing->tenant_id)
            ->where('p.key', 'cases.manage')->exists();
        return $allowed ? $recipient : null;
    }

    public function writable(object $contact): bool
    {
        if ($contact->buyer_blocked_at || $contact->seller_blocked_at || $contact->admin_blocked_at) {
            return false;
        }
        // Se qualquer participante perdeu acesso, o outro conserva somente leitura.
        $members = DB::table('collab_conversation_members')
            ->where('conversation_id', $contact->conversation_id)->whereNull('removed_at')
            ->whereIn('user_id', [$contact->buyer_user_id, $contact->seller_user_id])->distinct()->count('user_id');
        if ((int) $members !== 2) {
            return false;
        }
        $listing = DB::table('marketplace_listings')->where('id', $contact->listing_id)->first();
        if (! $listing || (int) $listing->tenant_id !== (int) $contact->seller_tenant_id ||
            (int) $listing->consent_by !== (int) $contact->seller_user_id || ! $this->activeRecipient($listing)) {
            return false;
        }
        $buyer = User::withoutGlobalScope('tenant')->where('id', $contact->buyer_user_id)->first();
        if (! $buyer || ! WorkspaceMembershipRegistry::allowsPrimary($buyer, (int) $contact->buyer_tenant_id)) {
            return false;
        }
        return DB::table('users as u')->join('tenants as t', 't.id', '=', 'u.tenant_id')
            ->where('u.id', $contact->buyer_user_id)->where('u.tenant_id', $contact->buyer_tenant_id)
            ->where('u.is_active', true)->whereNull('u.privacy_closed_at')->where('t.is_active', true)->exists()
            && $this->listings->publicQuery()->where('l.id', $contact->listing_id)->exists();
    }

    public function payload(object $contact, object $actor): array
    {
        $buyer = (int) $contact->buyer_user_id === (int) $actor->id;
        $publicId = DB::table('marketplace_listings')->where('id', $contact->listing_id)->value('public_id');
        return [
            'conversation_id' => (int) $contact->conversation_id,
            'public_id' => $publicId,
            'title' => $contact->listing_title,
            'role' => $buyer ? 'buyer' : 'seller',
            'writable' => $this->writable($contact),
            'blocked_by_me' => (bool) ($buyer ? $contact->buyer_blocked_at : $contact->seller_blocked_at),
            'created_at' => $contact->created_at,
        ];
    }
}
