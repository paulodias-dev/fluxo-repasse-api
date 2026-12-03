<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Tenant;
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
        $response = $this->withToken($token)->getJson('/api/v1/platform/health')->assertOk()
            ->assertJsonPath('data.webhooks.environments.production.failed', 2)
            ->assertJsonPath('data.webhooks.environments.test.handled', 1)
            ->assertJsonPath('data.webhooks.environments.production.handled', 0);
        $this->assertContains('production_webhook_failures', $response->json('data.alerts'));
        $this->assertDatabaseCount('billing_webhook_daily_metrics', 2);
    }

    public function test_integrity_reports_counts_without_identifiers_or_mutating_records(): void
    {
        $jwt=$this->operator();
        $plan=DB::table('saas_plans')->where('default_free',true)->firstOrFail();
        $tenant=Tenant::query()->create(['name'=>'Integridade QA','slug'=>'integridade-qa','is_active'=>true]);
        foreach ([1,2] as $i) DB::table('saas_subscriptions')->insert([
            'id'=>(string)\Illuminate\Support\Str::uuid(),'tenant_id'=>$tenant->id,'plan_id'=>$plan->id,
            'environment'=>'production','channel'=>'mercado_pago','status'=>'authorized','monthly_cents'=>1000,
            'contract_cents'=>1000,'paid_until'=>now()->addDays(5),'created_at'=>now(),'updated_at'=>now(),
        ]);
        $this->withToken($jwt)->getJson('/api/v1/platform/health')->assertOk()
            ->assertJsonPath('data.integrity.checks.overlapping_production_rights',1)
            ->assertJsonPath('data.integrity.status','observed')
            ->assertDontSee('integridade-qa');
        $this->artisan('repasse:mvp:integrity',['--strict'=>true,'--json'=>true])->assertExitCode(1);
        $this->assertDatabaseCount('saas_subscriptions',2);
    }

    public function test_activation_deduplicates_signup_events_and_ignores_unregistered_workspaces(): void
    {
        $token = $this->operator();
        $tenantA = Tenant::query()->create(['name' => 'Coorte atual', 'slug' => 'coorte-atual', 'is_active' => true]);
        $tenantB = Tenant::query()->create(['name' => 'Coorte anterior', 'slug' => 'coorte-anterior', 'is_active' => true]);
        $a = User::factory()->create(['tenant_id' => $tenantA->id]);
        $b = User::factory()->create(['tenant_id' => $tenantB->id]);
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
