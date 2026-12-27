<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class MarketplaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('jwt.secret', str_repeat('marketplace-test-secret-', 4));
        config()->set('jwt.blacklist_enabled', true);
        Storage::fake('local');
    }

    public function test_public_marketplace_requires_moderation_and_never_exposes_private_vehicle_data(): void
    {
        [$owner, $token] = $this->operatorToken('marketplace-owner');
        $vehicle = $this->vehicle($token);
        $evidence = $this->withToken($token)->post('/api/v1/repasse-cases/'.$vehicle.'/evidence', [
            'file' => UploadedFile::fake()->image('veiculo.jpg'),
            'document_type' => 'foto_veiculo',
        ])->assertCreated()->json('data.id');

        $listing = $this->withToken($token)->postJson('/api/v1/marketplace/my-listings', [
            'repasse_case_id' => $vehicle,
            'title' => 'Oferta de teste',
            'description' => 'Descrição pública sem dados financeiros.',
            'seller_display_name' => 'Loja de teste',
            'city' => 'São Paulo',
            'state' => 'sp',
            'asking_price_cents' => 4500000,
            'is_negotiable' => true,
        ])->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->json('data.id');

        $this->withToken($token)->postJson('/api/v1/marketplace/my-listings/'.$listing.'/media', [
            'evidence_id' => $evidence,
            'is_cover' => true,
        ])->assertOk();

        $this->withToken($token)->postJson('/api/v1/marketplace/my-listings/'.$listing.'/submit', [
            'confirm_publication' => true,
        ])->assertOk()->assertJsonPath('data.status', 'pending_review');

        $this->getJson('/api/v1/marketplace/listings')->assertOk()->assertJsonPath('total', 0);

        $adminToken = $this->platformAdminToken();
        $this->withToken($adminToken)->getJson('/api/v1/platform/marketplace/listings?status=pending_review')
            ->assertOk()->assertJsonPath('data.0.status', 'pending_review');
        $this->withToken($adminToken)->getJson('/api/v1/platform/marketplace/overview')
            ->assertOk()
            ->assertJsonPath('data.pending_actions.listing_review.count', 1)
            ->assertJsonPath('data.pending_actions.listing_reports.count', 0)
            ->assertJsonPath('data.pending_actions.contact_reports.count', 0);
        $this->withToken($token)->getJson('/api/v1/platform/marketplace/listings/'.$listing)->assertForbidden();
        $detailAdmin = $this->withToken($adminToken)->getJson('/api/v1/platform/marketplace/listings/'.$listing)
            ->assertOk()->assertJsonPath('data.status', 'pending_review')->assertJsonMissingPath('data.plate')
            ->assertJsonCount(1, 'media')->assertJsonMissingPath('media.0.storage_path')->json();
        $adminMedia = '/api/v1/platform/marketplace/listings/'.$listing.'/media/'.$detailAdmin['media'][0]['id'];
        $this->withToken($token)->get($adminMedia)->assertForbidden();
        $this->withToken($adminToken)->get($adminMedia)->assertOk();
        $this->withToken($adminToken)->postJson('/api/v1/platform/marketplace/listings/'.$listing.'/review', [
            'decision' => 'approve',
        ])->assertOk()->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.review_reason', null);

        $public = $this->getJson('/api/v1/marketplace/listings')
            ->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.title', 'Oferta de teste')
            ->assertJsonMissingPath('data.0.vehicle.plate')
            ->json('data.0');
        $this->assertArrayNotHasKey('asking_price_cents', $public['vehicle']);
        $this->assertNotEmpty($public['cover_url']);

        $this->getJson('/api/v1/marketplace/listings?brand=Marca&model=Modelo&state=SP&city=S%C3%A3o%20Paulo&min_price_cents=4000000&sort=price_asc')
            ->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/v1/marketplace/listings?state=SE')
            ->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/v1/marketplace/filter-options')
            ->assertOk()->assertJsonPath('data.states.0', 'SP');
        $detail = $this->getJson('/api/v1/marketplace/listings/'.$public['public_id'])
            ->assertOk()->assertJsonPath('data.vehicle.brand', 'Marca privada')
            ->assertJsonMissingPath('data.vehicle.plate')
            ->json('data');
        $this->assertCount(1, $detail['media']);
        $mediaResponse = $this->get($detail['media'][0]['url'])->assertOk();
        $this->assertStringContainsString('no-store', $mediaResponse->headers->get('Cache-Control'));
        $expires = \Illuminate\Support\Facades\DB::table('marketplace_listings')->where('id', $listing)->value('publication_expires_at');
        \Illuminate\Support\Facades\DB::table('marketplace_listings')->where('id', $listing)->update(['publication_expires_at' => now()->subDay()]);
        $this->getJson('/api/v1/marketplace/listings/'.$public['public_id'])->assertNotFound();
        $this->withToken($adminToken)->getJson('/api/v1/platform/marketplace/overview?listing_id='.$listing)
            ->assertOk()->assertJsonPath('data.statuses.expired', 1)->assertJsonPath('data.statuses.published', 0);
        $this->withToken($adminToken)->getJson('/api/v1/platform/marketplace/listings?status=expired&listing_id='.$listing)
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.effective_status', 'expired');

        $this->get($detail['media'][0]['url'])->assertNotFound();
        $this->getJson('/api/v1/marketplace/listings')->assertOk()->assertJsonPath('total', 0);
        \Illuminate\Support\Facades\DB::table('marketplace_listings')->where('id', $listing)->update(['publication_expires_at' => $expires]);
        \Illuminate\Support\Facades\DB::table('repasse_cases')->where('id', $vehicle)->update(['sold_on' => now()->toDateString()]);
        $this->getJson('/api/v1/marketplace/listings/'.$public['public_id'])->assertNotFound();
        $this->get($detail['media'][0]['url'])->assertNotFound();
        \Illuminate\Support\Facades\DB::table('repasse_cases')->where('id', $vehicle)->update(['sold_on' => null]);
        $this->withToken($adminToken)->postJson('/api/v1/marketplace/listings/'.$public['public_id'].'/report', [
            'category' => 'misleading',
            'details' => 'Denúncia de teste para a fila de moderação.',
        ])->assertCreated();
        $this->withToken($adminToken)->getJson('/api/v1/platform/marketplace/overview')
            ->assertOk()->assertJsonPath('data.pending_actions.listing_reports.count', 1);
        $this->withToken($adminToken)->getJson('/api/v1/platform/marketplace/reports?status=pending')
            ->assertOk()->assertJsonPath('data.0.title', 'Oferta de teste');
        $report = $this->withToken($adminToken)->getJson('/api/v1/platform/marketplace/reports?status=pending')
            ->json('data.0.id');
        $this->withToken($adminToken)->postJson('/api/v1/platform/marketplace/reports/'.$report.'/resolve', [
            'decision' => 'dismiss', 'reason' => 'Denúncia revisada e não confirmada.',
        ])->assertOk()->assertJsonPath('data.resolution', 'dismissed');
        $this->withToken($adminToken)->getJson('/api/v1/platform/marketplace/overview')
            ->assertOk()->assertJsonPath('data.pending_actions.listing_reports.count', 0);
        $reporter = User::factory()->create(['password' => 'Strong-Passphrase-123!']);
        \Illuminate\Support\Facades\DB::table('marketplace_listing_reports')->insert([
            'marketplace_listing_id' => $listing,
            'reporter_user_id' => $reporter->id,
            'category' => 'fraud',
            'details' => 'Denúncia que deve pausar a publicação.',
            'status' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $secondReport = $this->withToken($adminToken)->getJson('/api/v1/platform/marketplace/reports?status=pending')
            ->assertOk()->json('data.0.id');
        $this->withToken($adminToken)->postJson('/api/v1/platform/marketplace/reports/'.$secondReport.'/resolve', [
            'decision' => 'pause', 'reason' => 'Publicação pausada até a verificação do relato.',
        ])->assertOk()->assertJsonPath('data.resolution', 'paused');
        $this->getJson('/api/v1/marketplace/listings')->assertOk()->assertJsonPath('total', 0);
        $this->assertDatabaseHas('marketplace_listing_events', [
            'marketplace_listing_id' => $listing,
            'event_type' => 'admin_approve',
            'to_status' => 'published',
        ]);
    }

    public function test_marketplace_non_approval_decisions_require_justification_without_password(): void
    {
        [, $token] = $this->operatorToken('marketplace-review-reason');
        $vehicle = $this->vehicle($token);
        $listing = $this->withToken($token)->postJson('/api/v1/marketplace/my-listings', [
            'repasse_case_id' => $vehicle,
            'title' => 'Anúncio para recusa',
            'seller_display_name' => 'Loja de teste',
        ])->assertCreated()->json('data.id');
        $this->withToken($token)->postJson('/api/v1/marketplace/my-listings/'.$listing.'/submit', [
            'confirm_publication' => true,
        ])->assertOk()->assertJsonPath('data.status', 'pending_review');

        $admin = $this->platformAdminToken();
        $this->withToken($admin)->postJson('/api/v1/platform/marketplace/listings/'.$listing.'/review', [
            'decision' => 'reject',
        ])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->withToken($admin)->postJson('/api/v1/platform/marketplace/listings/'.$listing.'/review', [
            'decision' => 'reject',
            'reason' => 'Dados insuficientes para publicação.',
        ])->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.review_reason', 'Dados insuficientes para publicação.');
    }

    public function test_marketplace_approval_does_not_require_password_or_mfa(): void
    {
        config()->set('auth.platform_mfa_required', true);
        [, $ownerToken] = $this->operatorToken('marketplace-approval-without-mfa');
        $vehicle = $this->vehicle($ownerToken);
        $listing = $this->withToken($ownerToken)->postJson('/api/v1/marketplace/my-listings', [
            'repasse_case_id' => $vehicle,
            'title' => 'Oferta sem segundo fator',
            'seller_display_name' => 'Loja de teste',
        ])->assertCreated()->json('data.id');
        $this->withToken($ownerToken)->postJson('/api/v1/marketplace/my-listings/'.$listing.'/submit', [
            'confirm_publication' => true,
        ])->assertOk()->assertJsonPath('data.status', 'pending_review');

        $admin = $this->platformAdminToken(false);
        $this->withToken($admin)->postJson('/api/v1/platform/marketplace/listings/'.$listing.'/review', [
            'decision' => 'approve',
        ])->assertOk()->assertJsonPath('data.status', 'published');
    }

    public function test_owner_can_pause_but_cannot_edit_a_published_listing_until_paused(): void
    {
        [, $token] = $this->operatorToken('marketplace-pause-owner');
        $vehicle = $this->vehicle($token);
        $listing = $this->withToken($token)->postJson('/api/v1/marketplace/my-listings', [
            'repasse_case_id' => $vehicle,
            'title' => 'Oferta pausável',
            'seller_display_name' => 'Loja de teste',
        ])->assertCreated()->json('data.id');
        $this->withToken($token)->postJson('/api/v1/marketplace/my-listings/'.$listing.'/submit', [
            'confirm_publication' => true,
        ])->assertOk()->assertJsonPath('data.status', 'pending_review');

        $this->withToken($token)->postJson('/api/v1/marketplace/my-listings/'.$listing.'/pause')
            ->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_marketplace_routes_require_cases_permission_for_management(): void
    {
        $user = User::factory()->create(['password' => 'Strong-Passphrase-123!']);
        $token = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'Strong-Passphrase-123!',
        ])->assertOk()->json('access_token');

        $this->withToken($token)->getJson('/api/v1/marketplace/my-listings')->assertForbidden();
        $this->getJson('/api/v1/marketplace/listings')->assertOk();
    }

    public function test_marketplace_rejects_document_images_and_revokes_reclassified_photos(): void
    {
        [, $token] = $this->operatorToken('marketplace-photo-safety');
        $vehicle = $this->vehicle($token);
        $document = $this->withToken($token)->post('/api/v1/repasse-cases/'.$vehicle.'/evidence', [
            'file' => UploadedFile::fake()->image('documento.jpg'), 'document_type' => 'crlv',
        ])->assertCreated()->json('data.id');
        $photo = $this->withToken($token)->post('/api/v1/repasse-cases/'.$vehicle.'/evidence', [
            'file' => UploadedFile::fake()->image('veiculo.jpg'), 'document_type' => 'foto_veiculo',
        ])->assertCreated()->json('data.id');
        $id = $this->withToken($token)->postJson('/api/v1/marketplace/my-listings', [
            'repasse_case_id' => $vehicle, 'title' => 'Veículo de teste', 'seller_display_name' => 'Loja de teste',
        ])->assertCreated()->json('data.id');
        $this->withToken($token)->postJson('/api/v1/marketplace/my-listings/'.$id.'/media', [
            'evidence_id' => $document,
        ])->assertNotFound();
        $attached = $this->withToken($token)->postJson('/api/v1/marketplace/my-listings/'.$id.'/media', [
            'evidence_id' => $photo,
        ])->assertOk()->json('data.media.0.id');
        $this->withToken($token)->patchJson('/api/v1/marketplace/my-listings/'.$id.'/media/order', [
            'media_ids' => [$attached], 'cover_id' => $attached,
        ])->assertOk()->assertJsonPath('data.media.0.is_cover', true);
        $this->withToken($token)->patchJson('/api/v1/repasse-cases/'.$vehicle.'/evidence/'.$photo, [
            'document_type' => 'crlv',
        ])->assertOk();
        $this->withToken($token)->patchJson('/api/v1/repasse-cases/'.$vehicle.'/evidence/'.$photo, [
            'document_type' => 'foto_veiculo',
        ])->assertOk();
        $this->withToken($token)->postJson('/api/v1/marketplace/my-listings/'.$id.'/submit', [
            'confirm_publication' => true,
        ])->assertOk()->assertJsonPath('data.status', 'pending_review');
    }

    public function test_marketplace_supports_parts_accessories_and_services_without_photos(): void
    {
        [, $token] = $this->operatorToken('marketplace-generic-items');
        $vehicle = $this->vehicle($token);

        $part = $this->withToken($token)->postJson('/api/v1/marketplace/my-listings', [
            'listing_type' => 'part', 'repasse_case_id' => $vehicle,
            'title' => 'Motor de partida seminovo', 'seller_display_name' => 'Auto Peças',
            'category' => 'Elétrica', 'item_condition' => 'used',
            'origin_type' => 'linked_vehicle', 'quantity' => 2,
            'asking_price_cents' => 35000, 'price_type' => 'fixed',
        ])->assertCreated()->assertJsonPath('data.listing_type', 'part')->json('data.id');
        $secondPart = $this->withToken($token)->postJson('/api/v1/marketplace/my-listings', [
            'listing_type' => 'part', 'repasse_case_id' => $vehicle,
            'title' => 'Alternador para reparo', 'seller_display_name' => 'Auto Peças',
            'category' => 'Elétrica', 'item_condition' => 'for_repair',
            'origin_type' => 'linked_vehicle', 'price_type' => 'quote',
        ])->assertCreated()->json('data.id');
        $service = $this->withToken($token)->postJson('/api/v1/marketplace/my-listings', [
            'listing_type' => 'service', 'title' => 'Funilaria e pintura',
            'seller_display_name' => 'Oficina', 'category' => 'Funilaria e pintura',
            'price_type' => 'quote',
        ])->assertCreated()->assertJsonPath('data.listing_type', 'service')->json('data.id');
        $accessory = $this->withToken($token)->postJson('/api/v1/marketplace/my-listings', [
            'listing_type' => 'accessory', 'title' => 'Rack de teto',
            'seller_display_name' => 'Acessórios', 'category' => 'Exterior',
            'item_condition' => 'new', 'origin_type' => 'own_stock',
            'price_type' => 'fixed', 'asking_price_cents' => 120000,
        ])->assertCreated()->json('data.id');

        foreach ([$part, $secondPart, $service, $accessory] as $id) {
            $this->withToken($token)->postJson('/api/v1/marketplace/my-listings/'.$id.'/submit', [
                'confirm_publication' => true,
            ])->assertOk()->assertJsonPath('data.status', 'pending_review');
        }

        $admin = $this->platformAdminToken();
        foreach ([$part, $secondPart, $service, $accessory] as $id) {
            $this->withToken($admin)->postJson('/api/v1/platform/marketplace/listings/'.$id.'/review', [
                'decision' => 'approve',
            ])->assertOk()->assertJsonPath('data.status', 'published');
        }

        $this->getJson('/api/v1/marketplace/listings?listing_type=part')
            ->assertOk()->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.vehicle', null);
        $this->getJson('/api/v1/marketplace/listings?listing_type=service')
            ->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.cover_url', null);
    }

    public function test_marketplace_cannot_attach_a_photo_from_another_tenant(): void
    {
        [, $ownerToken] = $this->operatorToken('marketplace-isolation-owner');
        [, $otherToken] = $this->operatorToken('marketplace-isolation-other', true);
        $vehicle = $this->vehicle($ownerToken);
        $otherVehicle = $this->vehicle($otherToken);
        $photo = $this->withToken($otherToken)->post('/api/v1/repasse-cases/'.$otherVehicle.'/evidence', [
            'file' => UploadedFile::fake()->image('outro.jpg'), 'document_type' => 'foto_veiculo',
        ])->assertCreated()->json('data.id');
        $listing = $this->withToken($ownerToken)->postJson('/api/v1/marketplace/my-listings', [
            'repasse_case_id' => $vehicle, 'title' => 'Veículo exclusivo', 'seller_display_name' => 'Loja de teste',
        ])->assertCreated()->json('data.id');
        $this->withToken($ownerToken)->postJson('/api/v1/marketplace/my-listings/'.$listing.'/media', [
            'evidence_id' => $photo,
        ])->assertNotFound();
        $this->withToken($otherToken)->getJson('/api/v1/marketplace/my-listings/'.$listing)->assertNotFound();
    }

    public function test_marketplace_rejects_invalid_filter_ranges(): void
    {
        $this->getJson('/api/v1/marketplace/listings?min_year=2025&max_year=2020')
            ->assertUnprocessable()->assertJsonValidationErrors('max_year');
        $this->getJson('/api/v1/marketplace/listings?sort=invalid')
            ->assertUnprocessable()->assertJsonValidationErrors('sort');
    }

    public function test_commercial_marketplace_is_idempotent_and_separate_from_vehicle_collaboration(): void
    {
        [$owner, $seller] = $this->operatorToken('commercial-seller', true);
        [$buyerUser, $buyer] = $this->operatorToken('commercial-buyer', true);
        [, $third] = $this->operatorToken('commercial-third', true);
        $vehicle = $this->vehicle($seller);
        $photo = $this->withToken($seller)->post('/api/v1/repasse-cases/'.$vehicle.'/evidence', [
            'file' => UploadedFile::fake()->image('foto.jpg'), 'document_type' => 'foto_veiculo',
        ])->assertCreated()->json('data.id');
        $listing = $this->withToken($seller)->postJson('/api/v1/marketplace/my-listings', [
            'repasse_case_id' => $vehicle, 'title' => 'Anúncio comercial', 'seller_display_name' => 'Loja',
        ])->assertCreated()->json('data');
        $id = $listing['id'];
        $public = '/api/v1/marketplace/listings/'.$listing['public_id'];
        $this->withToken($seller)->postJson('/api/v1/marketplace/my-listings/'.$id.'/media', ['evidence_id' => $photo])->assertOk();
        $this->withToken($seller)->postJson('/api/v1/marketplace/my-listings/'.$id.'/submit', ['confirm_publication' => true])->assertOk();
        $this->withToken($buyer)->putJson($public.'/favorite')->assertNotFound();
        $this->withToken($buyer)->postJson($public.'/interest')->assertNotFound();
        $admin = $this->platformAdminToken();
        $this->withToken($admin)->postJson('/api/v1/platform/marketplace/listings/'.$id.'/review', [
            'decision' => 'approve',
        ])->assertOk();
        $this->withToken($seller)->postJson($public.'/interest')->assertUnprocessable();
        $this->withToken($buyer)->putJson($public.'/favorite')->assertOk();
        $this->withToken($buyer)->putJson($public.'/favorite')->assertOk();
        $this->withToken($buyer)->getJson('/api/v1/marketplace/favorites')->assertJsonPath('total', 1);
        $this->withToken($third)->getJson('/api/v1/marketplace/favorites')->assertJsonPath('total', 0);
        $chat = $this->withToken($buyer)->postJson($public.'/interest')->assertCreated()->json('data.conversation_id');
        $this->withToken($buyer)->postJson($public.'/interest')->assertOk()->assertJsonPath('data.conversation_id', $chat);
        $this->assertDatabaseCount('marketplace_contacts', 1);
        $this->assertDatabaseCount('collab_messages', 1);
        $this->assertDatabaseCount('user_connections', 0);
        $this->assertDatabaseCount('vehicle_access_grants', 0);
        $this->assertDatabaseHas('collab_notifications', ['recipient_id' => $owner->id, 'type' => 'new_message']);
        $chatPath = '/api/v1/connections/chats/'.$chat;
        $this->withToken($third)->getJson($chatPath.'/messages')->assertNotFound();
        $this->withToken($third)->getJson($chatPath.'/context')->assertNotFound();
        $this->withToken($third)->getJson($chatPath.'/stream')->assertNotFound();
        $this->withToken($third)->getJson('/api/v1/marketplace/contacts/'.$chat)->assertNotFound();
        $this->withToken($buyer)->getJson($chatPath.'/context')
            ->assertOk()->assertJsonPath('data.kind', 'marketplace')->assertJsonPath('data.marketplace.writable', true);
        $this->withToken($buyer)->getJson('/api/v1/repasse-cases/'.$vehicle)->assertNotFound();
        $this->withToken($seller)->getJson($chatPath.'/messages')->assertOk()->assertJsonPath('data.0.sender_id', 0);
        $this->withToken($seller)->getJson('/api/v1/marketplace/contacts?role=seller')->assertJsonPath('data.0.unread', 1);
        $attempt = (string) \Illuminate\Support\Str::uuid();
        $payload = ['body' => 'Olá, está disponível.', 'request_key' => $attempt];
        $message = $this->withToken($seller)->postJson($chatPath.'/messages', $payload)
            ->assertCreated()->assertJsonPath('data.created', true)->json('data.id');
        $this->withToken($seller)->postJson($chatPath.'/messages', $payload)
            ->assertOk()->assertJsonPath('data.id', $message)->assertJsonPath('data.created', false);
        $this->withToken($seller)->postJson($chatPath.'/messages', ['body' => 'Outra mensagem', 'request_key' => $attempt])->assertConflict();
        $this->withToken($buyer)->post($chatPath.'/messages', [
            'body' => 'Anexo proibido',
            'request_key' => (string) \Illuminate\Support\Str::uuid(),
            'file' => UploadedFile::fake()->image('documento.jpg'),
        ], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertDatabaseCount('collab_messages', 2);
        $this->withToken($buyer)->getJson($chatPath.'/messages')->assertOk()->assertJsonCount(2, 'data');
        $memberQuery = \Illuminate\Support\Facades\DB::table('collab_conversation_members')
            ->where('conversation_id', $chat)->where('user_id', $buyerUser->id);
        $memberQuery->update(['removed_at' => now()]);
        $this->withToken($buyer)->postJson($public.'/interest')->assertNotFound();
        $this->withToken($buyer)->getJson('/api/v1/marketplace/contacts')->assertOk()->assertJsonPath('total', 0);
        $this->withToken($seller)->getJson($chatPath.'/context')->assertOk()->assertJsonPath('data.marketplace.writable', false);
        $this->withToken($seller)->postJson($chatPath.'/messages', [
            'body' => 'Sem destinatário autorizado', 'request_key' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertConflict();
        // Restaurar a fixture apenas para testar os demais estados independentes.
        $memberQuery->update(['removed_at' => null]);
        $this->withToken($seller)->patchJson('/api/v1/marketplace/contacts/'.$chat.'/block', ['blocked' => true])->assertOk();
        $this->withToken($buyer)->postJson($chatPath.'/messages', ['body' => 'Bloqueado', 'request_key' => (string) \Illuminate\Support\Str::uuid()])->assertConflict();
        $this->withToken($buyer)->patchJson('/api/v1/marketplace/contacts/'.$chat.'/block', ['blocked' => false])->assertJsonPath('data.writable', false);
        $this->withToken($seller)->patchJson('/api/v1/marketplace/contacts/'.$chat.'/block', ['blocked' => false])->assertJsonPath('data.writable', true);
        $this->getJson($public)->assertOk();
        $this->withToken($seller)->getJson('/api/v1/marketplace/my-listings/'.$id.'/metrics')
            ->assertJsonPath('data.favorites', 1)->assertJsonPath('data.contacts', 1)->assertJsonPath('data.detail_views', 1);
        $this->withToken($buyer)->getJson('/api/v1/marketplace/my-listings/'.$id.'/metrics')->assertNotFound();
        $reportPath = '/api/v1/marketplace/contacts/'.$chat.'/report';
        $this->withToken($third)->postJson($reportPath, ['category' => 'spam'])->assertNotFound();
        $report = $this->withToken($buyer)->postJson($reportPath, ['category' => 'harassment', 'details' => 'Relato explícito para moderação.'])->assertOk()->json('data.id');
        $this->withToken($buyer)->postJson($reportPath, ['category' => 'other'])->assertOk()->assertJsonPath('data.id', $report);
        $this->assertDatabaseCount('marketplace_contact_reports', 1);
        $this->withToken($admin)->getJson('/api/v1/platform/marketplace/overview?listing_id='.$id)
            ->assertOk()->assertJsonPath('data.pending_actions.contact_reports.count', 1);
        $this->withToken($buyer)->getJson('/api/v1/platform/marketplace/contact-reports')->assertForbidden();
        $this->withToken($admin)->getJson('/api/v1/platform/marketplace/contact-reports?listing_id='.$id.'&category=harassment')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonMissingPath('data.0.reporter_user_id')->assertJsonMissingPath('data.0.conversation_id');
        $this->withToken($admin)->postJson('/api/v1/platform/marketplace/contact-reports/'.$report.'/resolve', [
            'decision' => 'restrict', 'reason' => 'Restrição após revisão do relato.',
        ])->assertOk();
        $this->withToken($admin)->getJson('/api/v1/platform/marketplace/overview?listing_id='.$id)
            ->assertOk()->assertJsonPath('data.contact_reports', 1)->assertJsonPath('data.contacts', 1)->assertJsonPath('data.favorites', 1)
            ->assertJsonPath('data.pending_actions.contact_reports.count', 0);
        $this->assertDatabaseHas('marketplace_contact_reports', ['id' => $report, 'status' => 'resolved', 'resolution' => 'restrict']);
        $this->assertDatabaseHas('platform_client_audits', ['resource' => 'market_contact_report', 'resource_id' => $report, 'action' => 'report_resolved']);
        $this->withToken($buyer)->patchJson('/api/v1/marketplace/contacts/'.$chat.'/block', ['blocked' => false])->assertJsonPath('data.writable', false);
        $this->withToken($seller)->patchJson('/api/v1/marketplace/contacts/'.$chat.'/block', ['blocked' => false])->assertJsonPath('data.writable', false);
        $this->withToken($buyer)->postJson($chatPath.'/messages', ['body' => 'Tentativa após restrição administrativa', 'request_key' => (string) \Illuminate\Support\Str::uuid()])->assertConflict();
        $this->withToken($buyer)->getJson($chatPath.'/messages')->assertOk()->assertJsonCount(2, 'data');
        $this->withToken($buyer)->getJson($chatPath.'/context')
            ->assertOk()->assertJsonPath('data.marketplace.writable', false);
        $this->withToken($seller)->postJson('/api/v1/marketplace/my-listings/'.$id.'/pause')->assertOk();
        $this->withToken($buyer)->getJson('/api/v1/marketplace/favorites')->assertJsonPath('data.0.available', false)->assertJsonPath('data.0.listing', null);
        $this->withToken($buyer)->getJson($chatPath.'/messages')->assertOk();
        $this->withToken($buyer)->postJson($chatPath.'/messages', ['body' => 'Indisponível', 'request_key' => (string) \Illuminate\Support\Str::uuid()])->assertConflict();
        $this->withToken($buyer)->deleteJson($public.'/favorite')->assertOk();
        $this->withToken($buyer)->getJson('/api/v1/marketplace/favorites')->assertJsonPath('total', 0);

        // Fixture de revogação do membership, sem confundir restrição comercial
        // (somente leitura) com perda completa da autorização de acesso.
        \Illuminate\Support\Facades\DB::table('collab_conversation_members')
            ->where('conversation_id', $chat)->where('user_id', $buyerUser->id)
            ->update(['removed_at' => now()]);
        foreach (['/context', '/messages', '/stream'] as $endpoint) {
            $this->withToken($buyer)->getJson($chatPath.$endpoint)->assertNotFound();
        }
        $this->withToken($buyer)->postJson($chatPath.'/read')->assertNotFound();
        $this->withToken($buyer)->getJson('/api/v1/marketplace/contacts/'.$chat)->assertNotFound();
        $this->withToken($buyer)->getJson('/api/v1/marketplace/contacts')->assertOk()->assertJsonPath('total', 0);
        $this->withToken($seller)->getJson('/api/v1/marketplace/contacts?role=seller')->assertOk()->assertJsonPath('total', 1);
        $this->withToken($seller)->getJson($chatPath.'/messages')->assertOk()->assertJsonCount(2, 'data');

    }

    /** @return array{0: User, 1: string} */
    private function operatorToken(string $slug, bool $separateTenant = false): array
    {
        $attributes = ['password' => 'Strong-Passphrase-123!'];
        if ($separateTenant) {
            $attributes['tenant_id'] = Tenant::query()->create(['slug' => $slug, 'name' => 'Empresa isolada', 'is_active' => true])->id;
        }
        $user = User::factory()->create($attributes);
        $role = Role::query()->create([
            'tenant_id' => $user->tenant_id,
            'slug' => $slug,
            'name' => 'Operador de marketplace',
        ]);
        $permission = Permission::query()->firstOrCreate(['key' => 'cases.manage']);
        $role->permissions()->syncWithoutDetaching([$permission->id]);
        $user->roles()->syncWithoutDetaching([$role->id]);
        $token = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'Strong-Passphrase-123!',
        ])->assertOk()->json('access_token');

        return [$user, $token];
    }

    private function platformAdminToken(bool $grantMfa = true): string
    {
        $user = User::factory()->create(['password' => 'Strong-Passphrase-123!']);
        $role = Role::query()->firstOrCreate(
            ['slug' => 'platform_admin'],
            ['name' => 'Administrador técnico']
        );
        $permission = Permission::query()->firstOrCreate(['key' => 'users.manage']);
        $role->permissions()->syncWithoutDetaching([$permission->id]);
        $user->roles()->syncWithoutDetaching([$role->id]);

        $jwt = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'Strong-Passphrase-123!',
        ])->assertOk()->json('access_token');
        if ($grantMfa) {
            $token = bin2hex(random_bytes(32));
            \Illuminate\Support\Facades\DB::table('platform_mfa_grants')->insert([
                'token_hash' => hash('sha256', $token), 'user_id' => $user->id, 'jwt_hash' => hash('sha256', $jwt),
                'expires_at' => now()->addMinutes(30), 'created_at' => now(),
            ]);
            $this->withHeader('X-Platform-MFA', $token);
        }
        return $jwt;
    }

    private function vehicle(string $token): int
    {
        return $this->withToken($token)->postJson('/api/v1/repasse-cases', [
            'title' => 'Veículo interno',
            'plate' => 'ABC1234',
            'brand' => 'Marca privada',
            'model' => 'Modelo privado',
            'purchase_amount_cents' => 1000000,
            'sale_amount_cents' => 2000000,
        ])->assertCreated()->json('data.id');
    }
}
