<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\PlatformScopes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class PlatformGovernanceTest extends TestCase
{
    use RefreshDatabase;

    private function operator(): User
    {
        $user = User::factory()->create(['password' => 'Strong-Operator-123!']);
        $role = Role::query()->firstOrCreate(['slug' => 'platform_admin', 'tenant_id' => null], ['name' => 'Admin plataforma']);
        $user->roles()->attach($role->id);
        return $user;
    }

    private function mfa(User $user, string $jwt): void
    {
        $token = bin2hex(random_bytes(32));
        DB::table('platform_mfa_grants')->insert(['token_hash' => hash('sha256', $token), 'user_id' => $user->id,
            'jwt_hash' => hash('sha256', $jwt), 'expires_at' => now()->addMinutes(30), 'created_at' => now()]);
        $this->withToken($jwt)->withHeader('X-Platform-MFA', $token);
    }

    public function test_policy_requires_mfa_dependencies_and_snapshot_and_revokes_sessions(): void
    {
        config()->set('auth.platform_mfa_required', false);
        $actor = $this->operator();
        $target = $this->operator();
        $jwt = auth('api')->login($actor);
        $base = '/api/v1/platform/console/governance';
        $rows = $this->withToken($jwt)->getJson($base.'/operators')->assertOk()->assertDontSee($target->email)->json('data');
        $policy = collect($rows)->firstWhere('id', $target->id);
        $payload = ['scopes' => ['moderation.read'], 'expected_sha' => $policy['scope_sha'], 'password' => 'Strong-Operator-123!', 'reason' => 'Revisão de menor privilégio'];
        $path = $base.'/operators/'.$target->id.'/policy';
        $this->putJson($path, $payload)->assertForbidden()->assertJsonPath('code', 'platform_mfa_required');
        $this->mfa($actor, $jwt);
        $this->putJson($base.'/operators/'.$actor->id.'/policy', $payload)->assertForbidden();
        $this->putJson($path, array_replace($payload, ['scopes' => ['moderation.write']]))->assertUnprocessable();
        $this->putJson($path, array_replace($payload, ['scopes' => ['governance.read', 'governance.write']]))->assertUnprocessable();
        $this->putJson($path, $payload)->assertOk()->assertJsonPath('data.restricted', true);
        $this->assertSame((int) $target->auth_version + 1, (int) $target->fresh()->auth_version);
        $this->putJson($path, $payload)->assertConflict();
        $this->getJson($base.'/operators/'.$target->id.'/history')->assertOk()->assertJsonPath('data.0.actor_id', $actor->id);
        $this->getJson($base.'/audit?source=policy')->assertOk()->assertJsonPath('data.0.action', 'policy_changed')
            ->assertJsonMissingPath('data.0.reason')->assertJsonMissingPath('data.0.before_scopes')->assertDontSee($payload['password']);
    }

    public function test_privacy_review_is_non_destructive_and_rejects_stale_preview(): void
    {
        config()->set('auth.platform_mfa_required', false);
        $actor = $this->operator();
        $user = User::factory()->create();
        $id = DB::table('account_deletion_requests')->insertGetId(['tenant_id' => $user->tenant_id, 'user_id' => $user->id,
            'status' => 'pending', 'requested_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->mfa($actor, auth('api')->login($actor));
        $path = '/api/v1/platform/privacy/requests/'.$id;
        $sha = $this->getJson($path.'/preview')->assertOk()->json('data.review_sha');
        $payload = ['decision' => 'follow_up', 'expected_sha' => $sha, 'reason' => 'Revisar política de retenção', 'password' => 'Strong-Operator-123!'];
        $this->postJson($path.'/review', $payload)->assertCreated();
        $this->getJson($path.'/reviews')->assertOk()->assertJsonPath('data.0.decision', 'follow_up')->assertDontSee($user->email);
        $this->assertDatabaseHas('account_deletion_requests', ['id' => $id, 'status' => 'pending']);
        $this->assertTrue($user->fresh()->is_active);
        DB::table('account_deletion_requests')->where('id', $id)->update(['status' => 'processing']);
        $this->postJson($path.'/review', $payload)->assertConflict();
    }

    public function test_every_platform_route_is_explicitly_scoped(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/platform/')) continue;
            $path = substr($route->uri(), strlen('api/v1/platform/'));
            if (str_starts_with($path, 'mfa/') || $path === 'capabilities') continue;
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $this->assertNotEmpty(PlatformScopes::requiredScopes($method.' '.$path), $method.' '.$path);
            }
        }
    }
}
