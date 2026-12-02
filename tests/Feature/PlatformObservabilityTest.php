<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\WebhookDeliveryMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PlatformObservabilityTest extends TestCase
{
    use RefreshDatabase;

    private function operator(): string
    {
        config()->set('auth.platform_mfa_required', false);
        $u = User::factory()->create();
        $r = Role::query()->firstOrCreate(['slug' => 'platform_admin', 'tenant_id' => null], ['name' => 'Admin plataforma']);
        $u->roles()->attach($r->id);

        return auth('api')->login($u);
    }

    public function test_health_counts_deliveries_without_disclosing_payload_and_separates_environments(): void
    {
        $token = $this->operator();
        WebhookDeliveryMetrics::record('production', 'payment', 'failed');
        WebhookDeliveryMetrics::record('production', 'payment', 'failed');
        WebhookDeliveryMetrics::record('test', 'payment', 'handled');
        WebhookDeliveryMetrics::record('invalid', 'payment', 'failed');
        $this->withToken($token)->getJson('/api/v1/platform/health')->assertOk()
            ->assertJsonPath('data.webhooks.environments.production.failed', 2)
            ->assertJsonPath('data.webhooks.environments.test.handled', 1)
            ->assertJsonPath('data.webhooks.environments.production.handled', 0)
            ->assertJsonFragment(['production_webhook_failures']);
        $this->assertDatabaseCount('billing_webhook_daily_metrics', 2);
    }

    public function test_activation_deduplicates_signup_events_and_ignores_unregistered_workspaces(): void
    {
        $token = $this->operator();
        $a = User::factory()->create();
        $b = User::factory()->create();
        foreach (['account_registered', 'account_registered_social'] as $type) {
            DB::table('auth_security_events')->insert(['tenant_id' => $a->tenant_id, 'user_id' => $a->id, 'event_type' => $type, 'created_at' => now()]);
        }
        DB::table('auth_security_events')->insert(['tenant_id' => $b->tenant_id, 'user_id' => $b->id, 'event_type' => 'account_registered_social', 'created_at' => now()->subDays(45)]);
        $this->withToken($token)->getJson('/api/v1/platform/analytics/activation?days=30')->assertOk()
            ->assertJsonPath('data.cohort.all.registered', 1)->assertJsonPath('data.cohort.email.registered', 1)
            ->assertJsonPath('data.cohort.social.registered', 0)->assertJsonPath('data.cohort.all.payment_approved', 0);
        $this->getJson('/api/v1/platform/analytics/activation?days=90')->assertOk()->assertJsonPath('data.cohort.all.registered', 2);
        $this->getJson('/api/v1/platform/analytics/activation?days=500')->assertUnprocessable();
    }
}
