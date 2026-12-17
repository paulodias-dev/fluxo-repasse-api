<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PlatformVehicleConsoleTest extends TestCase
{
    use RefreshDatabase;

    private function operator(): User
    {
        config()->set('auth.platform_mfa_required', false);
        $actor = User::factory()->create(['password' => 'Operator-Strong-123!']);
        $role = Role::query()->firstOrCreate(['slug' => 'platform_admin', 'tenant_id' => null], ['name' => 'Admin plataforma']);
        $actor->roles()->attach($role->id);
        $jwt = auth('api')->login($actor);
        $token = bin2hex(random_bytes(32));
        DB::table('platform_mfa_grants')->insert(['token_hash' => hash('sha256', $token), 'user_id' => $actor->id, 'jwt_hash' => hash('sha256', $jwt), 'expires_at' => now()->addMinutes(30), 'created_at' => now()]);
        $this->withToken($jwt)->withHeader('X-Platform-MFA', $token);
        return $actor;
    }

    private function fixture(string $slug): array
    {
        $tenant = Tenant::create(['name' => $slug, 'slug' => $slug, 'is_active' => true]);
        $owner = User::factory()->create(['tenant_id' => $tenant->id]);
        $id = DB::table('repasse_cases')->insertGetId(['tenant_id' => $tenant->id, 'created_by' => $owner->id, 'title' => $slug, 'status' => 'draft', 'plate' => 'ABC1D23', 'purchase_amount_cents' => 100000, 'created_at' => now(), 'updated_at' => now()]);
        $entry = DB::table('repasse_case_financial_entries')->insertGetId(['tenant_id' => $tenant->id, 'repasse_case_id' => $id, 'kind' => 'expense', 'status' => 'realized', 'category' => 'Revisão', 'description' => 'Manutenção', 'amount_cents' => 5000, 'effective_on' => '2026-12-17', 'created_at' => now(), 'updated_at' => now()]);
        return [$tenant, $id, $entry];
    }

    private function authBody(): array
    {
        return ['password' => 'Operator-Strong-123!', 'reason' => 'Investigação administrativa autorizada'];
    }

    private function path(int $id): string
    {
        return "/api/v1/platform/console/vehicles/{$id}";
    }

    public function test_grant_is_bound_to_vehicle_and_expires_or_can_be_revoked(): void
    {
        $this->operator();
        [, $a] = $this->fixture('vehicle-console-alfa');
        [, $b] = $this->fixture('vehicle-console-beta');
        $this->getJson($this->path($a).'/360')->assertOk()->assertJsonMissingPath('data.purchase_amount_cents');
        $this->getJson($this->path($a).'/private')->assertForbidden()->assertJsonPath('code', 'vehicle_access_required');
        $this->postJson($this->path($a).'/access', $this->authBody())->assertOk();
        $this->getJson($this->path($a).'/private')->assertOk()->assertJsonPath('data.finance.current_cost_cents', 105000);
        $this->getJson($this->path($b).'/private')->assertForbidden();
        $this->deleteJson($this->path($a).'/access')->assertOk();
        $this->getJson($this->path($a).'/entries')->assertForbidden();
        $this->postJson($this->path($a).'/access', $this->authBody())->assertOk();
        DB::table('platform_vehicle_access')->where('vehicle_id', $a)->update(['expires_at' => now()->subSecond()]);
        $this->getJson($this->path($a).'/entries')->assertForbidden();
        $this->assertDatabaseHas('platform_client_audits', ['resource' => 'vehicle', 'resource_id' => $a, 'action' => 'private_access_revoked']);
    }

    public function test_finance_replacement_preserves_original_and_denies_cross_vehicle_entry(): void
    {
        $this->operator();
        [, $a, $entry] = $this->fixture('replacement-alfa');
        [, $b, $foreign] = $this->fixture('replacement-beta');
        $url = $this->path($a);
        $this->postJson($url.'/access', $this->authBody())->assertOk();
        $payload = [...$this->authBody(), 'description' => 'Manutenção corrigida', 'amount_cents' => 6000, 'effective_on' => '2026-12-17'];
        $this->postJson($url."/entries/{$foreign}/replace", $payload)->assertNotFound();
        $new = $this->postJson($url."/entries/{$entry}/replace", $payload)->assertOk()->json('data.id');
        $this->assertDatabaseHas('repasse_case_financial_entries', ['id' => $entry, 'amount_cents' => 5000]);
        $this->assertNotNull(DB::table('repasse_case_financial_entries')->where('id', $entry)->value('voided_at'));
        $this->assertDatabaseHas('repasse_case_financial_entries', ['id' => $new, 'replaces_entry_id' => $entry, 'amount_cents' => 6000]);
        $this->assertNull(DB::table('repasse_case_financial_entries')->where('id', $foreign)->value('voided_at'));
        $this->postJson($url."/entries/{$entry}/replace", $payload)->assertConflict();
        $this->getJson($url.'/private')->assertOk()->assertJsonPath('data.finance.current_cost_cents', 106000);
    }

    public function test_basic_operator_scope_cannot_grant_private_access(): void
    {
        $actor = $this->operator();
        [, $id] = $this->fixture('vehicle-scope');
        DB::table('platform_operator_scopes')->insert(['user_id' => $actor->id, 'scopes' => json_encode(['vehicles.read']), 'created_at' => now(), 'updated_at' => now()]);
        $this->getJson($this->path($id).'/360')->assertOk();
        $this->postJson($this->path($id).'/access', $this->authBody())->assertForbidden();
    }
}
