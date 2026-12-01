<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

final class ProgressiveRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('jwt.secret', str_repeat('integration-test-only-', 3));
        config()->set('jwt.blacklist_enabled', true);
        config()->set('auth.require_email_verification', false);
        Notification::fake();
    }

    private function registration(): array
    {
        return [
            'name' => 'Conta Pessoal Teste',
            'email' => 'pessoal@example.test',
            'password' => 'Senha-Forte-123!',
            'password_confirmation' => 'Senha-Forte-123!',
            'terms_accepted' => true,
            'usage_profile' => 'particular',
        ];
    }

    public function test_registration_without_company_provisions_one_isolated_environment(): void
    {
        $before = Tenant::query()->count();
        $payload = $this->registration();
        $token = $this->postJson('/api/v1/auth/register', $payload)
            ->assertCreated()->json('access_token');
        $user = User::query()->where('email', $payload['email'])->firstOrFail();

        $this->assertDatabaseHas('tenants', ['id' => $user->tenant_id, 'name' => $payload['name']]);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'usage_profile' => 'particular', 'company_name' => null]);
        $this->assertSame($before + 1, Tenant::query()->count());
        $this->postJson('/api/v1/auth/register', $payload)->assertUnprocessable();
        $this->assertSame($before + 1, Tenant::query()->count());

        $profile = $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();
        $profile->assertJsonPath('data.usage_profile', 'particular')->assertJsonPath('data.tenant_id', $user->tenant_id);
        $permissions = $profile->json('data.permissions');
        $roles = $profile->json('data.roles');

        $this->withToken($token)->patchJson('/api/v1/auth/usage-profile', ['usage_profile' => 'lojista'])
            ->assertOk()->assertJsonPath('data.usage_profile', 'lojista');
        $after = $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();
        $after->assertJsonPath('data.usage_profile', 'lojista')->assertJsonPath('data.tenant_id', $user->tenant_id);
        $this->assertEqualsCanonicalizing($permissions, $after->json('data.permissions'));
        $this->assertEqualsCanonicalizing($roles, $after->json('data.roles'));

        $this->withToken($token)->postJson('/api/v1/auth/profile', [
            'name' => $payload['name'], 'email' => $payload['email'], 'usage_profile' => 'repassador',
        ])->assertOk()->assertJsonPath('data.usage_profile', 'repassador');
    }

    public function test_profile_rejects_unknown_category_and_privilege_injection(): void
    {
        $this->patchJson('/api/v1/auth/usage-profile', ['usage_profile' => 'repassador'])->assertUnauthorized();
        $this->postJson('/api/v1/auth/register', array_replace($this->registration(), ['usage_profile' => 'investidor']))
            ->assertUnprocessable()->assertJsonValidationErrors('usage_profile');

        $token = $this->postJson('/api/v1/auth/register', $this->registration())->assertCreated()->json('access_token');
        $this->withToken($token)->patchJson('/api/v1/auth/usage-profile', [
            'usage_profile' => 'repassador', 'tenant_id' => 999, 'roles' => ['platform_admin'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['tenant_id', 'roles']);
        $this->withToken($token)->patchJson('/api/v1/auth/usage-profile', ['usage_profile' => 'investidor'])
            ->assertUnprocessable()->assertJsonValidationErrors('usage_profile');
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.usage_profile', 'particular');
    }
}
