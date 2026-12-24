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
        $this->withToken($adminToken)->postJson('/api/v1/platform/marketplace/listings/'.$listing.'/review', [
            'decision' => 'approve', 'reason' => 'Publicação e mídia revisadas.', 'password' => 'Strong-Passphrase-123!',
        ])->assertOk()->assertJsonPath('data.status', 'published');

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
        $this->withToken($adminToken)->getJson('/api/v1/platform/marketplace/reports?status=pending')
            ->assertOk()->assertJsonPath('data.0.title', 'Oferta de teste');
        $report = $this->withToken($adminToken)->getJson('/api/v1/platform/marketplace/reports?status=pending')
            ->json('data.0.id');
        $this->withToken($adminToken)->postJson('/api/v1/platform/marketplace/reports/'.$report.'/resolve', [
            'decision' => 'dismiss', 'password' => 'Strong-Passphrase-123!',
            'reason' => 'Denúncia revisada e não confirmada.',
        ])->assertOk()->assertJsonPath('data.resolution', 'dismissed');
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
            'decision' => 'pause', 'password' => 'Strong-Passphrase-123!',
            'reason' => 'Publicação pausada até a verificação do relato.',
        ])->assertOk()->assertJsonPath('data.resolution', 'paused');
        $this->getJson('/api/v1/marketplace/listings')->assertOk()->assertJsonPath('total', 0);
        $this->assertDatabaseHas('marketplace_listing_events', [
            'marketplace_listing_id' => $listing,
            'event_type' => 'admin_approve',
            'to_status' => 'published',
        ]);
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
        ])->assertUnprocessable()->assertJsonValidationErrors('media');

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
        ])->assertUnprocessable()->assertJsonValidationErrors('media');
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

    private function platformAdminToken(): string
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
        $token = bin2hex(random_bytes(32));
        \Illuminate\Support\Facades\DB::table('platform_mfa_grants')->insert([
            'token_hash' => hash('sha256', $token), 'user_id' => $user->id, 'jwt_hash' => hash('sha256', $jwt),
            'expires_at' => now()->addMinutes(30), 'created_at' => now(),
        ]);
        $this->withHeader('X-Platform-MFA', $token);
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
