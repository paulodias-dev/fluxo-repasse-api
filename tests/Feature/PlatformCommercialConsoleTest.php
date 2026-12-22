<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PlatformCommercialConsoleTest extends TestCase
{
    use RefreshDatabase;

    private function operator(?array $scopes = null, bool $mfa = true): User
    {
        config()->set('auth.platform_mfa_required', false);
        $actor = User::factory()->create(['password' => 'Console-Strong-123!']);
        $role = Role::query()->firstOrCreate(['slug' => 'platform_admin', 'tenant_id' => null], ['name' => 'Operador global']);
        $actor->roles()->attach($role->id);
        if ($scopes !== null) {
            DB::table('platform_operator_scopes')->insert(['user_id' => $actor->id, 'scopes' => json_encode($scopes), 'created_at' => now(), 'updated_at' => now()]);
        }
        $jwt = auth('api')->login($actor);
        $this->withToken($jwt);
        if ($mfa) {
            $token = bin2hex(random_bytes(32));
            DB::table('platform_mfa_grants')->insert(['user_id' => $actor->id, 'token_hash' => hash('sha256', $token), 'jwt_hash' => hash('sha256', $jwt), 'expires_at' => now()->addMinutes(30), 'created_at' => now()]);
            $this->withHeader('X-Platform-MFA', $token);
        }

        return $actor;
    }

    private function company(string $slug, array $fields = []): Tenant
    {
        $t = Tenant::create(['name' => $slug, 'slug' => Str::slug($slug), 'is_active' => true]);
        DB::table('tenants')->where('id', $t->id)->update($fields + ['saas_managed' => true]);

        return $t;
    }

    private function plan(): int
    {
        return DB::table('saas_plans')->insertGetId(['name' => 'Plano comercial QA', 'monthly_cents' => 5000, 'vehicle_limit' => 2, 'photo_limit' => 4, 'available' => true]);
    }

    private function subscription(Tenant $t, int $plan, string $env, array $extra = []): string
    {
        $id = (string) Str::uuid();
        DB::table('saas_subscriptions')->insert($extra + [
            'id' => $id, 'tenant_id' => $t->id, 'plan_id' => $plan,
            'environment' => $env, 'status' => 'authorized', 'monthly_cents' => 5000, 'contract_cents' => 5000,
            'paid_until' => now()->addDays(5), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function charge(Tenant $t, string $sub, string $env, string $status, int $amount, int $refund = 0): int
    {
        return DB::table('saas_charges')->insertGetId(['tenant_id' => $t->id, 'subscription_id' => $sub, 'environment' => $env, 'provider_id' => (string) Str::uuid(),
            'status' => $status, 'amount_cents' => $amount, 'refunded_cents' => $refund, 'created_at' => now()->subDays(2), 'updated_at' => now()]);
    }

    public function test_global_operator_and_independent_scopes(): void
    {
        $this->getJson('/api/v1/platform/console/commercial/summary')->assertUnauthorized();
        $normal = User::factory()->create();
        $this->withToken(auth('api')->login($normal))->getJson('/api/v1/platform/console/pending')->assertForbidden();
        $this->operator(['analytics.read']);
        $this->getJson('/api/v1/platform/analytics/overview')->assertOk();
        $this->getJson('/api/v1/platform/analytics/drilldown?metric=users_new')->assertForbidden();
        $this->getJson('/api/v1/platform/console/commercial/summary')->assertForbidden();
        $this->getJson('/api/v1/platform/console/pending')->assertForbidden();
        $this->operator(['commercial.read']);
        $this->getJson('/api/v1/platform/console/commercial/summary')->assertOk();
        $this->postJson('/api/v1/platform/console/pending/review', [])->assertForbidden();
    }

    public function test_recurring_and_revenue_match_filtered_rows_and_exclude_cancelled_and_sandbox(): void
    {
        $this->operator();
        $t = $this->company('Comercial principal');
        $plan = $this->plan();
        $old = $this->subscription($t, $plan, 'production', ['created_at' => now()->subMonth()]);
        $prod = $this->subscription($t, $plan, 'production');
        $test = $this->subscription($t, $plan, 'test', ['monthly_cents' => 9000]);
        $cancelledCompany = $this->company('Comercial cancelada');
        $this->subscription($cancelledCompany, $plan, 'production', ['cancelled_at' => now()]);
        $this->charge($t, $prod, 'production', 'approved', 5000, 100);
        $this->charge($t, $old, 'production', 'pending', 5000);
        $this->charge($t, $prod, 'production', 'in_process', 5000);
        $this->charge($t, $test, 'test', 'approved', 9000);
        $root = '/api/v1/platform/console/commercial/';
        $this->getJson($root.'summary')->assertOk()->assertJsonPath('metrics.recurring', 1)->assertJsonPath('metrics.mrr_cents', 5000)
            ->assertJsonPath('metrics.revenue_cents', 4900)->assertJsonPath('metrics.pending', 2);
        $this->getJson($root.'subscriptions?status=recurring')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $prod)->assertJsonMissingPath('data.0.checkout_url');
        $this->getJson($root.'charges?status=pending')->assertOk()->assertJsonPath('total', 2)->assertJsonMissingPath('data.0.provider_id');
        $this->getJson($root.'summary?environment=test')->assertOk()->assertJsonPath('metrics.revenue_cents', 9000);
        $this->getJson('/api/v1/platform/analytics/overview')->assertOk()->assertJsonPath('metrics.mrr_cents', 5000)->assertJsonPath('metrics.revenue_cents', 4900);
        $this->getJson($root.'charges?environment=unknown')->assertUnprocessable();
        $this->getJson($root.'charges?from=2024-01-01&to=2025-12-31')->assertUnprocessable();
    }

    public function test_effective_quota_and_conversion_use_production_only(): void
    {
        $this->operator();
        $plan = $this->plan();
        $t = $this->company('Quota QA', ['saas_plan_id' => $plan]);
        $paid = $this->subscription($t, $plan, 'production', ['snapshot_at' => now(), 'plan_name_snapshot' => 'Snapshot QA', 'vehicle_limit_snapshot' => 1, 'photo_limit_snapshot' => null]);
        $this->subscription($t, $plan, 'test', ['vehicle_limit_snapshot' => 99, 'snapshot_at' => now()]);
        DB::table('repasse_cases')->insert(['tenant_id' => $t->id, 'title' => 'Veículo em estoque', 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
        $conversion = $this->company('Conversão QA');
        $u = User::factory()->create(['tenant_id' => $conversion->id]);
        DB::table('users')->where('id', $u->id)->update(['last_activity' => now()]);
        $this->getJson('/api/v1/platform/console/commercial/accounts?segment=quota&search=Quota')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.subscription_id', $paid)->assertJsonPath('data.0.plan_name', 'Snapshot QA')->assertJsonPath('data.0.vehicle_limit', 1)->assertJsonPath('data.0.photo_limit', null);
        $this->getJson('/api/v1/platform/console/commercial/accounts?segment=conversion&search=Convers')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $conversion->id);
        $this->getJson('/api/v1/platform/console/pending?kind=vehicle_quota&search=Quota')->assertOk()->assertJsonPath('items.total', 1)->assertJsonPath('items.data.0.quantity', 1);
    }

    public function test_pending_requires_mfa_password_and_revision_and_preserves_source(): void
    {
        $this->operator(null, false);
        $t = $this->company('Pendencia QA', ['created_at' => now()->subDays(25)]);
        $url = '/api/v1/platform/console/pending';
        $body = ['kind' => 'idle_company', 'environment' => 'platform', 'resource_id' => (string) $t->id, 'state' => 'in_progress', 'revision' => 0, 'reason' => 'Contato de acompanhamento iniciado', 'password' => 'Console-Strong-123!'];
        $this->getJson($url.'?kind=idle_company&search=Pendencia')->assertOk()->assertJsonPath('items.total', 1)->assertJsonPath('items.data.0.state', 'open');
        $this->postJson($url.'/review', $body)->assertForbidden()->assertJsonPath('code', 'platform_mfa_required');
        $this->operator();
        $this->postJson($url.'/review', array_replace($body, ['password' => 'wrong']))->assertForbidden();
        $this->postJson($url.'/review', $body)->assertOk()->assertJsonPath('data.revision', 1)->assertJsonPath('source_changed', false);
        $this->postJson($url.'/review', $body)->assertConflict();
        $this->postJson($url.'/review', array_replace($body, ['revision' => 1, 'state' => 'reviewed']))->assertOk()->assertJsonPath('data.revision', 2);
        $this->getJson($url.'?kind=idle_company&search=Pendencia&state=reviewed')->assertOk()->assertJsonPath('items.total', 1);
        $this->getJson($url.'/history?kind=idle_company')->assertOk()->assertJsonPath('total', 2)->assertDontSee('Console-Strong');
        DB::table('tenants')->where('id', $t->id)->update(['is_active' => false]);
        $this->postJson($url.'/review', array_replace($body, ['revision' => 2, 'state' => 'open']))->assertConflict();
        $this->getJson($url.'?kind=idle_company&search=Pendencia')->assertOk()->assertJsonPath('items.total', 0);
        $this->getJson($url.'/history?kind=idle_company')->assertOk()->assertJsonPath('total', 2);
    }

    public function test_drilldown_matches_count_and_is_paginated_with_no_private_fields(): void
    {
        $this->operator();
        $this->company('Drilldown QA');
        $m = $this->getJson('/api/v1/platform/analytics/overview?days=7')->assertOk()->json('metrics.companies_new');
        $this->getJson('/api/v1/platform/analytics/drilldown?metric=companies_new&days=7&per_page=10')->assertOk()
            ->assertJsonPath('items.total', $m)->assertJsonMissingPath('items.data.0.owner_email');
        $this->getJson('/api/v1/platform/analytics/drilldown?metric=unknown')->assertUnprocessable();
    }

    public function test_integration_signal_is_separated_by_environment(): void
    {
        $this->operator();
        foreach (['production', 'test'] as $env) {
            DB::table('billing_webhook_daily_metrics')->insert(['day' => now()->toDateString(), 'environment' => $env, 'kind' => 'payment', 'outcome' => 'failed', 'deliveries' => $env === 'production' ? 2 : 7, 'last_seen_at' => now()]);
        }
        $this->getJson('/api/v1/platform/console/pending?kind=webhook_failure')->assertOk()->assertJsonPath('items.total', 1)->assertJsonPath('items.data.0.quantity', 2);
        $this->getJson('/api/v1/platform/console/pending?kind=webhook_failure&environment=test')->assertOk()->assertJsonPath('items.data.0.quantity', 7);
    }
}
