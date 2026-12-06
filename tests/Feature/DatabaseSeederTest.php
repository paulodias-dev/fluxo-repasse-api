<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Services\CommercialTermsService;
use App\Services\DistributionTemplateService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_loads_demo_data_in_testing_without_environment_flags(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseCount('tenants', 2);
        $this->assertDatabaseCount('users', 4);
        $this->assertDatabaseCount('repasse_cases', 6);
    }

    public function test_demo_mvp_fixtures_are_idempotent_without_paid_charges(): void
    {
        $this->seed(DatabaseSeeder::class);
        $counts=[];
        foreach(['tenants','users','repasse_cases','saas_plans','user_connections','vehicle_access_grants','vehicle_society_agreements','vehicle_society_members','vehicle_collaboration_requests','repasse_case_checklist_sets','collab_conversations','collab_conversation_members'] as $table) $counts[$table]=DB::table($table)->count();
        $this->seed(DatabaseSeeder::class);
        foreach($counts as $table=>$count) $this->assertDatabaseCount($table,$count);
        $this->assertDatabaseHas('saas_plans',['name'=>'Profissional (DEMO)','annual_cents'=>29900]);
        $this->assertDatabaseHas('vehicle_society_agreements',['state'=>'pending']);
        $this->assertSame(10000,(int)DB::table('vehicle_society_members')->sum('share_bps'));
        $this->assertDatabaseCount('saas_charges',0);
        $this->assertDatabaseCount('saas_subscriptions',0);
        $this->assertDatabaseCount('activation_milestones',0);
        $this->assertDatabaseCount('collab_conversations',1);
        $this->assertDatabaseCount('collab_conversation_members',2);
        $invite=DB::table('vehicle_collaboration_requests')->where('status','pending')->first();
        $this->assertSame(['documents_read','documents_write'],\App\Services\VehicleGrantScopes::resolve($invite));
        $this->assertDatabaseHas('vehicle_collaboration_requests',['status'=>'pending','include_history'=>false]);
    }

    public function test_seeded_journey_exposes_granular_invitation_and_preserves_isolation(): void
    {
        config()->set('jwt.secret',str_repeat('demo-isolation-test-',4));
        config()->set('jwt.blacklist_enabled',true);
        $this->seed(DatabaseSeeder::class);
        $invite=DB::table('vehicle_collaboration_requests')->where('status','pending')->firstOrFail();
        $recipient=\App\Models\User::withoutGlobalScope('tenant')->findOrFail($invite->recipient_id);
        $owner=\App\Models\User::withoutGlobalScope('tenant')->findOrFail($invite->sender_id);
        $recipientToken=auth('api')->login($recipient);
        $ownerToken=auth('api')->login($owner);
        $this->withToken($recipientToken)->getJson('/api/v1/repasse-cases/'.$invite->vehicle_id)->assertNotFound();
        $inbox=$this->getJson('/api/v1/connections/invitations')->assertOk();
        $digest=$inbox->json('incoming.0.scope_digest');
        $grant=$this->postJson('/api/v1/connections/invitations/'.$invite->id.'/respond',['accept'=>true,'scope_digest'=>$digest])->assertOk()->json('data.grant_id');
        $shared='/api/v1/shared-vehicles/'.$grant;
        $this->getJson($shared)->assertOk()->assertJsonCount(0,'data.entries')->assertJsonPath('data.entries_pagination',null);
        $this->getJson($shared.'/documents?page=1')->assertOk()->assertJsonPath('current_page',1);
        $this->postJson($shared.'/finance',[])->assertForbidden();
        $this->withToken($ownerToken)->deleteJson('/api/v1/vehicles/'.$invite->vehicle_id.'/collaboration/grants/'.$grant)->assertOk();
        $this->withToken($recipientToken)->getJson($shared)->assertNotFound();
        $this->assertDatabaseCount('saas_charges',0);
        $this->assertDatabaseCount('saas_subscriptions',0);
        $this->assertDatabaseCount('activation_milestones',0);
    }

    public function test_demo_revision_hashes_survive_json_object_key_normalization(): void
    {
        $this->seed(DatabaseSeeder::class);
        $tenant = Tenant::query()->where('slug', 'demo-alfa')->firstOrFail();
        request()->attributes->set('verified_tenant_id', (int) $tenant->id);

        try {
            $templateVersion = DB::table('repasse_distribution_versions')
                ->where('tenant_id', $tenant->id)->firstOrFail();
            $this->normalizeJsonColumn('repasse_distribution_versions', (int) $templateVersion->id, 'snapshot');

            app(DistributionTemplateService::class)->version(
                (int) $templateVersion->template_id,
                (int) $templateVersion->revision
            );

            $term = DB::table('repasse_commercial_terms')
                ->where('tenant_id', $tenant->id)->firstOrFail();
            $this->normalizeJsonColumn('repasse_commercial_terms', (int) $term->id, 'template_snapshot');
            $this->normalizeJsonColumn('repasse_commercial_terms', (int) $term->id, 'conditions');

            $termVersion = DB::table('repasse_commercial_term_versions')
                ->where('tenant_id', $tenant->id)->firstOrFail();
            $this->normalizeJsonColumn('repasse_commercial_term_versions', (int) $termVersion->id, 'snapshot');

            $shown = app(CommercialTermsService::class)->show(
                (int) $term->repasse_case_id,
                (int) $term->id
            );
            $this->assertSame((int) $term->id, $shown['id']);
            app(CommercialTermsService::class)->version(
                (int) $term->repasse_case_id,
                (int) $term->id,
                (int) $termVersion->revision
            );
        } finally {
            request()->attributes->remove('verified_tenant_id');
        }
    }

    private function normalizeJsonColumn(string $table, int $id, string $column): void
    {
        $raw = DB::table($table)->where('id', $id)->value($column);
        $value = json_decode((string) $raw, true, 512, JSON_THROW_ON_ERROR);
        DB::table($table)->where('id', $id)->update([
            $column => json_encode($this->sortJsonObjects($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
    }

    private function sortJsonObjects(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $item) {
            $value[$key] = $this->sortJsonObjects($item);
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }
}
