<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\TenantRoles;
use App\Services\PrivacyProfileClosure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PrivacyProfileClosureTest extends TestCase
{
    use RefreshDatabase;

    private function requestFor(User $user): int
    {
        return DB::table('account_deletion_requests')->insertGetId([
            'tenant_id'=>$user->tenant_id,'user_id'=>$user->id,'status'=>'pending','requested_at'=>now(),'created_at'=>now(),'updated_at'=>now(),
        ]);
    }
    public function test_export_is_identity_only_and_global_revocation_invalidates_jwt(): void
    {
        $user = User::factory()->create(['name' => 'Titular exportado']);
        $other = User::factory()->create(['name' => 'Terceiro não exportado']);
        $jwt = auth('api')->login($user);
        $response = $this->withToken($jwt)->getJson('/api/v1/auth/privacy/export')->assertOk()
            ->assertJsonPath('profile.id', $user->id)->assertJsonPath('profile.email', $user->email);
        $response->assertDontSee($other->email)->assertDontSee($user->password);
        $this->getJson('/api/v1/auth/privacy/export?user_id='.$other->id)->assertUnprocessable();
        $this->postJson('/api/v1/auth/privacy/revoke-sessions', ['confirm' => true, 'user_id' => $other->id])->assertUnprocessable();
        $this->postJson('/api/v1/auth/privacy/revoke-sessions', ['confirm' => true])->assertOk();
        $this->assertSame((int) $user->auth_version + 1, (int) $user->fresh()->auth_version);
        $this->assertSame((int) $other->auth_version, (int) $other->fresh()->auth_version);
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->postJson('/api/v1/auth/refresh')->assertUnauthorized();
    }

    public function test_pending_deletion_can_be_cancelled_but_processing_cannot(): void
    {
        $user = User::factory()->create();
        $id = $this->requestFor($user);
        $token = auth('api')->login($user);
        $this->withToken($token)->getJson('/api/v1/auth/privacy/deletion')->assertOk()->assertJsonPath('data.id', $id);
        $this->deleteJson('/api/v1/auth/privacy/deletion')->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->deleteJson('/api/v1/auth/privacy/deletion')->assertOk()->assertJsonPath('data.status', 'cancelled');
        DB::table('account_deletion_requests')->where('id', $id)->update(['status' => 'processing']);
        $this->deleteJson('/api/v1/auth/privacy/deletion')->assertConflict();
        $this->assertTrue($user->fresh()->is_active);
    }

    public function test_admin_preview_does_not_close_profile(): void
    {
        config()->set('auth.platform_mfa_required', false);
        $user = User::factory()->create();
        $id = $this->requestFor($user);
        $normal = auth('api')->login($user);
        $this->withToken($normal)->getJson('/api/v1/platform/privacy/requests')->assertForbidden();
        $operator = User::factory()->create();
        $role = \App\Models\Role::query()->firstOrCreate(['slug' => 'platform_admin', 'tenant_id' => null], ['name' => 'Admin plataforma']);
        $operator->roles()->attach($role->id);
        $jwt = auth('api')->login($operator);
        $this->withToken($jwt)->getJson('/api/v1/platform/privacy/requests')->assertOk()
            ->assertJsonPath('data.0.id', $id)->assertDontSee($user->email);
        $this->getJson('/api/v1/platform/privacy/requests/'.$id.'/preview')->assertOk()->assertJsonPath('data.status', 'pending');
        $this->assertTrue($user->fresh()->is_active);
    }

    public function test_disabled_policy_and_privileged_accounts_fail_closed(): void
    {
        $user=User::factory()->create();
        $id=$this->requestFor($user);
        $service=app(PrivacyProfileClosure::class);
        config()->set('services.privacy_closure.enabled', false);
        $this->assertContains('approved_policy_required',$service->inspect($id,true)['blockers']);
        config()->set('services.privacy_closure.enabled',true);
        config()->set('services.privacy_closure.policy_version','qa-policy');
        $roles=TenantRoles::provision((int)$user->tenant_id);
        $user->roles()->sync([$roles['tenant_admin']->id]);
        $this->assertContains('administrator_requires_handover',$service->inspect($id,true)['blockers']);
        $this->assertTrue($user->fresh()->is_active);
    }

    public function test_preview_then_profile_closure_is_idempotent_and_preserves_other_user(): void
    {
        config()->set('services.privacy_closure.enabled',true);
        config()->set('services.privacy_closure.policy_version','qa-policy');
        $user=User::factory()->create();
        $other=User::factory()->create();
        $id=$this->requestFor($user);
        $service=app(PrivacyProfileClosure::class);
        $this->assertSame([], $service->inspect($id)['blockers']);
        $this->assertTrue($user->fresh()->is_active);
        $this->assertSame('profile_closed',$service->inspect($id,true)['status']);
        $closed=$user->fresh();
        $this->assertFalse($closed->is_active);
        $this->assertNotSame($user->email,$closed->email);
        $this->assertNotNull($closed->privacy_closed_at);
        $this->assertDatabaseHas('workspace_memberships', ['user_id' => $closed->id, 'tenant_id' => $closed->tenant_id, 'state' => 'revoked']);
        $this->assertDatabaseHas('workspace_memberships', ['user_id' => $other->id, 'tenant_id' => $other->tenant_id, 'state' => 'active']);
        $this->assertTrue($other->fresh()->is_active);
        $this->assertSame('profile_closed',$service->inspect($id,true)['status']);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $closed->is_active=true;
        $closed->save();
    }
}
