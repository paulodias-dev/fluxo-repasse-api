<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Services\WorkspaceMembershipRegistry;
use App\Support\TenantRoles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class WorkspaceMembershipTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('jwt.secret', str_repeat('workspace-membership-qa-', 4));
        config()->set('jwt.blacklist_enabled', true);
        config()->set('auth.require_workspace_membership', true);
    }

    private function actor(string $slug): array
    {
        $tenant = Tenant::query()->create(['name' => $slug, 'slug' => $slug, 'is_active' => true]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'password' => 'Senha-Forte-123!']);
        $roles = TenantRoles::provision((int) $tenant->id);
        $user->roles()->sync([$roles['tenant_admin']->id]);

        return [$tenant, $user];
    }

    public function test_primary_membership_created_and_list_is_private_even_with_secondary_row(): void
    {
        [$a, $userA] = $this->actor('workspace-a');
        [$b, $userB] = $this->actor('workspace-b');
        $this->assertDatabaseHas('workspace_memberships', ['user_id' => $userA->id, 'tenant_id' => $a->id, 'state' => 'active']);
        $this->assertDatabaseHas('workspace_memberships', ['user_id' => $userB->id, 'tenant_id' => $b->id, 'state' => 'active']);
        DB::table('workspace_memberships')->insert([
            'user_id' => $userA->id, 'tenant_id' => $b->id, 'state' => 'active',
            'origin' => 'qa', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertFalse(WorkspaceMembershipRegistry::allowsPrimary($userA, (int) $b->id));
        $this->getJson('/api/v1/auth/workspaces')->assertUnauthorized();
        $token = auth('api')->login($userA);
        $this->withToken($token)->withHeader('X-Tenant-Id', (string) $b->id)
            ->getJson('/api/v1/auth/workspaces?tenant_id='.$b->id)
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $a->id)
            ->assertJsonPath('current_workspace_id', $a->id)
            ->assertJsonPath('switching_enabled', false)
            ->assertJsonPath('data.0.roles.0', 'tenant_admin');
        $this->assertFalse(app(WorkspaceMembershipRegistry::class)->inspect()['primary_registry_ready']);
        $this->artisan('repasse:workspaces:check', ['--json' => true, '--strict' => true])->assertExitCode(1);
    }

    public function test_enforced_membership_rejects_old_access_and_refresh_after_revocation(): void
    {
        [$tenant, $user] = $this->actor('workspace-revoked');
        $token = auth('api')->login($user);
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();
        WorkspaceMembershipRegistry::revokeAll((int) $user->id, now());
        config()->set('auth.require_workspace_membership', false);
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
        config()->set('auth.require_workspace_membership', true);
        $this->withToken($token)->postJson('/api/v1/auth/refresh')->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'Senha-Forte-123!'])->assertForbidden();
        $this->assertDatabaseHas('workspace_memberships', ['user_id' => $user->id, 'tenant_id' => $tenant->id, 'state' => 'revoked']);
    }

    public function test_strict_check_passes_for_consistent_primary_registry_but_never_certifies_switching(): void
    {
        [$tenant, $user] = $this->actor('workspace-integrity');
        $result = app(WorkspaceMembershipRegistry::class)->inspect();
        $this->assertTrue($result['primary_registry_ready']);
        $this->assertFalse($result['switching_ready']);
        $this->artisan('repasse:workspaces:check', ['--json' => true, '--strict' => true])->assertExitCode(0);

        DB::table('workspace_memberships')->where('user_id', $user->id)->where('tenant_id', $tenant->id)->delete();
        $result = app(WorkspaceMembershipRegistry::class)->inspect();
        $this->assertSame(1, $result['issues']['missing_primary']);
        $this->assertFalse($result['primary_registry_ready']);
        $this->artisan('repasse:workspaces:check', ['--json' => true, '--strict' => true])->assertExitCode(1);
    }
}
