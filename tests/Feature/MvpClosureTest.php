<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Services\DemoQaManifest;
use App\Services\NativeStoreBilling;
use App\Support\TenantRoles;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SaasDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MvpClosureTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_manifest_is_scoped_and_does_not_export_secrets(): void
    {
        $this->seed(DatabaseSeeder::class);
        $manifest=DemoQaManifest::inspect();
        $this->assertSame('fluxo-repasse-demo-v1',$manifest['schema']);
        $this->assertNotSame($manifest['spaces']['alfa']['tenant_id'],$manifest['spaces']['beta']['tenant_id']);
        foreach ($manifest['spaces'] as $space) {
            $this->assertSame(['tenant_id','owner_id','viewer_id','vehicle_id'],array_keys($space));
            $this->assertDatabaseHas('repasse_cases',['id'=>$space['vehicle_id'],'tenant_id'=>$space['tenant_id']]);
        }
        $this->assertSame(29900,$manifest['plan']['annual_cents']);
        $this->artisan('repasse:qa:demo-manifest')->assertSuccessful();
        $this->assertDatabaseCount('saas_charges',0);
        $this->assertDatabaseCount('saas_subscriptions',0);
    }

    public function test_demo_seeder_rejects_email_bound_to_another_tenant(): void
    {
        $tenant=Tenant::create(['name'=>'Outro','slug'=>'not-demo','is_active'=>true]);
        $user=User::factory()->create(['tenant_id'=>$tenant->id,'email'=>'admin.demo-alfa@example.invalid']);
        try {
            $this->seed(SaasDemoSeeder::class);
            $this->fail('Conta externa recebeu papel DEMO.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('outro espaço',$e->getMessage());
        }
        $this->assertDatabaseMissing('role_user',['user_id'=>$user->id]);
        $this->assertDatabaseMissing('tenants',['slug'=>'demo-alfa']);
    }

    public function test_snapshot_comparison_ignores_json_order_but_not_types_or_values(): void
    {
        $offer=['channel'=>'google_play','plan_id'=>1,'contract_cents'=>1990,'base_plan'=>'monthly'];
        $reordered=array_reverse($offer,true);
        $this->assertTrue(NativeStoreBilling::sameSnapshot($offer,$reordered));
        $this->assertFalse(NativeStoreBilling::sameSnapshot($offer,array_replace($reordered,['contract_cents'=>'1990'])));
        $this->assertFalse(NativeStoreBilling::sameSnapshot($offer,array_replace($reordered,['contract_cents'=>2990])));
    }

    public function test_secondary_owner_can_request_recovery_only_for_signed_workspace(): void
    {
        config()->set('jwt.secret',str_repeat('closure-qa-',8));
        config()->set('jwt.blacklist_enabled',true);
        config()->set('auth.require_workspace_membership',true);
        config()->set('auth.workspace_pilot_enabled',true);
        config()->set('services.native_store.sandbox_enabled',true);
        $tenant=Tenant::create(['name'=>'Principal','slug'=>'closure-primary','is_active'=>true]);
        $owner=User::factory()->create(['tenant_id'=>$tenant->id,'password'=>'Senha-Forte-123!']);
        $roles=TenantRoles::provision((int)$tenant->id);
        $owner->roles()->sync([$roles['tenant_admin']->id]);
        $token=$this->postJson('/api/v1/auth/login',['email'=>$owner->email,'password'=>'Senha-Forte-123!'])->assertOk()->json('access_token');
        $workspace=$this->withToken($token)->postJson('/api/v1/auth/workspaces',['kind'=>'company','name'=>'Secundário QA','request_key'=>(string)Str::uuid()])->assertOk()->json('data.id');
        $secondary=$this->withToken($token)->postJson('/api/v1/auth/workspaces/switch',['workspace_id'=>$workspace])->assertOk()->json('access_token');
        DB::table('saas_plans')->insert(['name'=>'Recuperação QA','monthly_cents'=>1990,'google_monthly_sku'=>'qa.closure','google_monthly_base_plan'=>'monthly']);
        $offer=collect(NativeStoreBilling::offers('google_play'))->firstWhere('product_id','qa.closure');
        DB::table('tenants')->where('id',$workspace)->update(['store_account_token'=>(string)Str::uuid(),'store_checkout_channel'=>'google_play','store_checkout_until'=>now()->subMinute(),'store_checkout_snapshot'=>json_encode(['channel'=>'google_play']+$offer,JSON_THROW_ON_ERROR)]);
        $url='/api/v1/billing/native/recovery';
        $this->withToken($secondary)->postJson($url,['confirmed'=>true,'tenant_id'=>$tenant->id])->assertUnprocessable();
        $id=$this->postJson($url,['confirmed'=>true])->assertOk()->json('data.id');
        $this->assertDatabaseHas('native_checkout_recoveries',['id'=>$id,'tenant_id'=>$workspace]);
        $primary=$this->withToken($secondary)->postJson('/api/v1/auth/workspaces/switch',['workspace_id'=>$tenant->id])->assertOk()->json('access_token');
        $this->withToken($primary)->postJson($url,['confirmed'=>true])->assertConflict();
        $this->withToken($secondary)->postJson($url,['confirmed'=>true])->assertUnauthorized();
    }
}
