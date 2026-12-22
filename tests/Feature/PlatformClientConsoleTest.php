<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PlatformClientConsoleTest extends TestCase
{
    use RefreshDatabase;

    private function operator(bool $mfa = true): User
    {
        config()->set('auth.platform_mfa_required', false);
        $actor = User::factory()->create(['password' => 'Operator-Strong-123!']);
        $role = Role::query()->firstOrCreate(['slug' => 'platform_admin', 'tenant_id' => null], ['name' => 'Admin plataforma']);
        $actor->roles()->attach($role->id);
        $jwt = auth('api')->login($actor);
        $this->withToken($jwt);
        if ($mfa) {
            $token = bin2hex(random_bytes(32));
            DB::table('platform_mfa_grants')->insert(['token_hash' => hash('sha256', $token), 'user_id' => $actor->id, 'jwt_hash' => hash('sha256', $jwt), 'expires_at' => now()->addMinutes(30), 'created_at' => now()]);
            $this->withHeader('X-Platform-MFA', $token);
        }
        return $actor;
    }

    private function tenant(string $slug): Tenant
    {
        return Tenant::create(['name' => $slug, 'slug' => $slug, 'is_active' => true]);
    }

    public function test_directory_lists_primary_and_secondary_once_and_keeps_roles_contextual(): void
    {
        $this->operator();
        $a = $this->tenant('console-alfa');
        $b = $this->tenant('console-beta');
        $primary = User::factory()->create(['tenant_id' => $a->id]);
        $secondary = User::factory()->create(['tenant_id' => $b->id]);
        $other = User::factory()->create(['tenant_id' => $b->id]);
        DB::table('workspace_memberships')->insert(['user_id' => $secondary->id, 'tenant_id' => $a->id, 'origin' => 'pilot_invitation', 'state' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $response = $this->getJson("/api/v1/platform/console/companies/{$a->id}/users?sort=name&direction=asc")->assertOk();
        $this->assertEqualsCanonicalizing([$primary->id, $secondary->id], array_column($response->json('data'), 'id'));
        $response->assertJsonPath('total', 2)->assertDontSee($other->email)->assertDontSee('password');
        $this->getJson("/api/v1/platform/console/companies/{$a->id}/users?link=secondary")->assertOk()->assertJsonPath('data.0.id', $secondary->id)->assertJsonPath('data.0.link_type', 'secondary');
        $this->getJson("/api/v1/platform/console/users/{$secondary->id}")->assertOk()->assertJsonCount(2, 'data.links');
        $this->getJson('/api/v1/platform/console/companies?sort=unknown')->assertUnprocessable();
    }

    public function test_profile_write_requires_mfa_and_preserves_audit_and_auth_version(): void
    {
        $this->operator(false);
        $user = User::factory()->create();
        $body = ['name' => 'Nome corrigido', 'phone' => '79999999999', 'is_active' => false, 'reason' => 'Solicitação de suporte confirmada', 'password' => 'Operator-Strong-123!'];
        $url = "/api/v1/platform/console/users/{$user->id}";
        $this->patchJson($url, $body)->assertForbidden()->assertJsonPath('code', 'platform_mfa_required');
        $this->operator();
        $this->patchJson($url, [...$body, 'password' => 'invalid'])->assertForbidden();
        $this->patchJson($url, $body)->assertOk();
        $this->assertDatabaseHas('users', ['id' => $user->id, 'is_active' => false, 'auth_version' => $user->auth_version + 1]);
        $this->assertDatabaseHas('platform_client_audits', ['resource' => 'user', 'resource_id' => $user->id, 'action' => 'user_updated']);
        $this->getJson($url.'/audit')->assertOk()->assertJsonPath('data.0.after.name', 'Nome corrigido')->assertDontSee('79999999999')->assertDontSee('Operator-Strong');
    }

    public function test_membership_revocation_does_not_disable_identity_or_primary(): void
    {
        $this->operator();
        $a = $this->tenant('primary-console');
        $b = $this->tenant('secondary-console');
        $u = User::factory()->create(['tenant_id' => $a->id]);
        DB::table('workspace_memberships')->insert(['user_id' => $u->id, 'tenant_id' => $b->id, 'origin' => 'pilot_invitation', 'state' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $body = ['password' => 'Operator-Strong-123!', 'reason' => 'Revogação de vínculo solicitada'];
        $this->postJson("/api/v1/platform/console/users/{$u->id}/memberships/{$a->id}/revoke", $body)->assertConflict();
        $this->postJson("/api/v1/platform/console/users/{$u->id}/memberships/{$b->id}/revoke", $body)->assertOk();
        $this->assertDatabaseHas('workspace_memberships', ['user_id' => $u->id, 'tenant_id' => $b->id, 'state' => 'revoked', 'context_version' => 2]);
        $this->assertDatabaseHas('workspace_memberships', ['user_id' => $u->id, 'tenant_id' => $a->id, 'state' => 'active']);
        $this->assertDatabaseHas('users', ['id' => $u->id, 'is_active' => true, 'auth_version' => $u->auth_version]);
    }

    public function test_ordinary_user_cannot_use_console(): void
    {
        $user = User::factory()->create();
        $this->withToken(auth('api')->login($user))->getJson('/api/v1/platform/console/companies')->assertForbidden();
    }

    public function test_role_change_is_scoped_and_cannot_assign_foreign_or_global_role(): void
    {
        $actor = $this->operator();
        $a = $this->tenant('role-alfa-console');
        $b = $this->tenant('role-beta-console');
        $rolesA = \App\Support\TenantRoles::provision($a->id);
        $rolesB = \App\Support\TenantRoles::provision($b->id);
        $u = User::factory()->create(['tenant_id' => $a->id]);
        $u->roles()->attach($rolesA['tenant_user']->id);
        $url = "/api/v1/platform/console/users/{$u->id}/memberships/{$a->id}/role";
        $body = ['password' => 'Operator-Strong-123!', 'reason' => 'Ajuste de acesso solicitado'];
        $this->patchJson($url, [...$body, 'role_id' => $rolesB['tenant_admin']->id])->assertNotFound();
        $this->patchJson($url, [...$body, 'role_id' => $actor->roles()->where('slug', 'platform_admin')->firstOrFail()->id])->assertNotFound();
        $this->patchJson($url, [...$body, 'role_id' => $rolesA['tenant_admin']->id])->assertOk();
        $this->assertDatabaseHas('role_user', ['user_id' => $u->id, 'role_id' => $rolesA['tenant_admin']->id]);
        $this->patchJson($url, [...$body, 'role_id' => $rolesA['tenant_user']->id])->assertConflict();
    }

    public function test_read_only_operator_cannot_mutate_or_read_unauthorized_scope(): void
    {
        $actor = $this->operator();
        DB::table('platform_operator_scopes')->insert(['user_id' => $actor->id, 'scopes' => json_encode(['companies.read']), 'created_at' => now(), 'updated_at' => now()]);
        $this->getJson('/api/v1/platform/console/companies')->assertOk();
        $this->getJson('/api/v1/platform/console/users')->assertForbidden();
        $this->getJson('/api/v1/platform/console/vehicles')->assertForbidden();
        $this->patchJson("/api/v1/platform/console/companies/{$actor->tenant_id}", [])->assertForbidden();
    }
}
