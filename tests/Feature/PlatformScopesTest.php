<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\PlatformMfa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PlatformScopesTest extends TestCase
{
    use RefreshDatabase;

    public function test_restricted_operator_requires_mfa_and_cannot_cross_scope(): void
    {
        config()->set('auth.platform_mfa_required', false);
        $operator = User::factory()->create(['password' => 'Strong-Operator-123!']);
        $role = Role::query()->firstOrCreate(['slug' => 'platform_admin', 'tenant_id' => null], ['name' => 'Admin plataforma']);
        $operator->roles()->attach($role->id);
        DB::table('platform_operator_scopes')->insert([
            'user_id' => $operator->id, 'scopes' => json_encode(['moderation.read']), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $jwt = auth('api')->login($operator);
        $this->withToken($jwt)->getJson('/api/v1/platform/capabilities')->assertForbidden()->assertJsonPath('code', 'platform_mfa_required');
        $this->postJson('/api/v1/platform/mfa/enroll', ['password' => 'Strong-Operator-123!'])->assertOk();
        $row = DB::table('platform_mfa_credentials')->where('user_id', $operator->id)->first();
        $code = PlatformMfa::code(PlatformMfa::decrypt($row), intdiv(time(), 30));
        $token = $this->postJson('/api/v1/platform/mfa/confirm', ['code' => $code])->assertOk()->json('mfa_token');
        $this->withHeader('X-Platform-MFA', $token)->getJson('/api/v1/platform/capabilities')->assertOk()
            ->assertJsonPath('data.scopes', ['moderation.read'])->assertJsonPath('data.restricted', true);
        $this->getJson('/api/v1/platform/moderation/reports')->assertOk();
        $this->postJson('/api/v1/platform/moderation/reports/1/resolve', ['resolution' => 'reviewed'])->assertForbidden();
        $this->getJson('/api/v1/platform/plans')->assertForbidden();
        $this->getJson('/api/v1/platform/gateways')->assertForbidden();
        $this->getJson('/api/v1/platform/health')->assertForbidden();
        $this->getJson('/api/v1/platform/analytics/activation')->assertForbidden();
    }
}
