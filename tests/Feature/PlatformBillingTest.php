<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantRoles;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PlatformBillingTest extends TestCase
{
    use RefreshDatabase;

    private function company(): Tenant
    {
        $this->seed(AdminUserSeeder::class);
        $tenant=Tenant::create(['name'=>'Teste','slug'=>'plan-test','is_active'=>true]);
        $u=User::create(['tenant_id'=>$tenant->id,'name'=>'Admin','email'=>'billing@example.invalid',
            'password'=>'Senha&Aleatoria12345','email_verified_at'=>now()]);
        $roles=TenantRoles::provision($tenant->id);
        $u->roles()->sync([$roles['tenant_admin']->id]);
        $this->withToken(auth('api')->login($u));
        return $tenant;
    }

    public function test_quota_replay_reduction_and_tenant_admin_boundary(): void
    {
        $this->company();
        DB::table('saas_plans')->where('default_free',true)->update(['vehicle_limit'=>1]);
        $payload=['title'=>'Primeiro','plate'=>$this->qaVehiclePlate(),'request_key'=>(string)Str::uuid()];
        $this->postJson('/api/v1/repasse-cases',$payload)->assertCreated();
        $this->postJson('/api/v1/repasse-cases',$payload)->assertOk();
        DB::table('saas_plans')->where('default_free',true)->update(['vehicle_limit'=>0]);
        $this->postJson('/api/v1/repasse-cases',['title'=>'Segundo','plate'=>$this->qaVehiclePlate()])->assertConflict()->assertJsonPath('quota','vehicle_limit');
        $this->getJson('/api/v1/billing/overview')->assertOk()->assertJsonPath('active_vehicles',1);
        $this->getJson('/api/v1/platform/users')->assertForbidden();
    }

    public function test_snapshot_cancel_and_checkout_overlap_preserve_paid_rights(): void
    {
        $tenant=$this->company();
        $plan=DB::table('saas_plans')->insertGetId(['name'=>'Plano original','monthly_cents'=>2990,'vehicle_limit'=>5,'photo_limit'=>10]);
        $id=(string)Str::uuid();$until=now()->addDays(15)->toDateTimeString();
        DB::table('saas_subscriptions')->insert(['id'=>$id,'tenant_id'=>$tenant->id,'plan_id'=>$plan,'environment'=>'production','provider_id'=>'agreement-original','status'=>'authorized','monthly_cents'=>2990,'paid_until'=>$until,'plan_name_snapshot'=>'Plano original','vehicle_limit_snapshot'=>5,'photo_limit_snapshot'=>10,'snapshot_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        DB::table('saas_plans')->where('id',$plan)->update(['name'=>'Novo catálogo','vehicle_limit'=>1,'photo_limit'=>0,'monthly_cents'=>4990]);
        $this->getJson('/api/v1/billing/overview')->assertOk()->assertJsonPath('plan.name','Plano original')->assertJsonPath('plan.vehicle_limit',5)->assertJsonPath('plan.monthly_cents',2990);
        DB::table('saas_gateways')->where('environment','production')->update(['token'=>Crypt::encryptString('fake')]);
        Http::fake(['*/preapproval/agreement-original'=>Http::response(['status'=>'cancelled'])]);
        $this->postJson('/api/v1/billing/subscriptions/'.$id.'/cancel',['fallback_free'=>true])->assertNoContent();
        $this->getJson('/api/v1/billing/overview')->assertOk()->assertJsonPath('paid_subscription.status','cancelled')->assertJsonPath('rights_state','paid_cancelled')->assertJsonPath('plan.photo_limit',10);
        $this->postJson('/api/v1/billing/checkout',['plan_id'=>$plan,'request_key'=>(string)Str::uuid(),'expected_monthly_cents'=>4990])->assertConflict();
        $this->getJson('/api/v1/billing/history')->assertOk()->assertJsonPath('data.0.id',$id);
        DB::table('saas_subscriptions')->where('id',$id)->update(['paid_until'=>now()->subDay()]);
        $this->getJson('/api/v1/billing/overview')->assertOk()->assertJsonPath('plan.name','Gratuito')->assertJsonPath('paid_subscription',null);
    }

    public function test_annual_checkout_uses_contract_total_and_rejects_changed_price(): void
    {
        $tenant=$this->company();
        $plan=DB::table('saas_plans')->insertGetId(['name'=>'Anual','monthly_cents'=>2990,'annual_cents'=>29900]);
        DB::table('saas_gateways')->where('environment','production')->update(['active'=>true,'token'=>Crypt::encryptString('fake'),'secret'=>Crypt::encryptString('secret'),'return_url'=>'https://example.invalid']);
        $payload=['plan_id'=>$plan,'billing_period'=>'annual','expected_contract_cents'=>29900,'request_key'=>(string)Str::uuid()];
        $this->postJson('/api/v1/billing/checkout',array_replace($payload,['expected_contract_cents'=>1]))->assertConflict();
        Http::fake(['*/preapproval/search*'=>Http::response(['results'=>[]]),'*/preapproval'=>function($req){
            $this->assertSame(12,$req['auto_recurring']['frequency']);
            $this->assertEquals(299,$req['auto_recurring']['transaction_amount']);
            return Http::response(['id'=>'annual-agreement','external_reference'=>$req['external_reference'],'init_point'=>'https://www.mercadopago.com.br/checkout']);
        }]);
        $id=$this->postJson('/api/v1/billing/checkout',$payload)->assertOk()->json('id');
        $this->assertDatabaseHas('saas_subscriptions',['id'=>$id,'tenant_id'=>$tenant->id,'billing_period'=>'annual','contract_cents'=>29900,'monthly_cents'=>2492]);
        $this->postJson('/api/v1/billing/checkout',array_replace($payload,['billing_period'=>'monthly']))->assertConflict();
        $debit=\Carbon\CarbonImmutable::now()->startOfDay();
        Http::fake(['*/authorized_payments/annual-invoice'=>Http::response(['preapproval_id'=>'annual-agreement','payment'=>['id'=>77],'debit_date'=>$debit->toIso8601String()]),
            '*/v1/payments/77'=>Http::response(['id'=>77,'currency_id'=>'BRL','live_mode'=>true,'status'=>'approved','transaction_amount'=>299])]);
        \App\Services\MercadoSubscriptions::reconcileInvoice('production','annual-invoice',$id);
        $until=DB::table('saas_subscriptions')->where('id',$id)->value('paid_until');
        $this->assertSame($debit->utc()->addMonthsNoOverflow(12)->toDateTimeString(),$until);
        \App\Services\MercadoSubscriptions::reconcileInvoice('production','annual-invoice',$id);
        $this->assertSame($until,DB::table('saas_subscriptions')->where('id',$id)->value('paid_until'));
        $this->getJson('/api/v1/billing/overview')->assertJsonPath('paid_subscription.billing_period','annual')->assertJsonPath('paid_subscription.contract_cents',29900);
    }

    public function test_known_invoice_reconciliation_revokes_refunded_rights_and_preserves_cycle(): void
    {
        $tenant=$this->company();
        $id=(string)Str::uuid();
        $plan=DB::table('saas_plans')->insertGetId(['name'=>'QA pago','monthly_cents'=>1990]);
        DB::table('saas_subscriptions')->insert(['tenant_id'=>$tenant->id,'id'=>$id,'plan_id'=>$plan,'monthly_cents'=>1990,'environment'=>'test','provider_id'=>'qa-reconcile','status'=>'authorized','created_at'=>now(),'updated_at'=>now()]);
        DB::table('saas_gateways')->where('environment','test')->update(['token'=>Crypt::encryptString('fake'),'active'=>true]);
        $debit=now()->subDay()->startOfDay()->utc();
        $remoteDate=$debit->toIso8601String();
        $refund=0;
        Http::fake(['*/authorized_payments/qa-invoice'=>function()use(&$remoteDate){return Http::response(['preapproval_id'=>'qa-reconcile','payment'=>['id'=>77],'debit_date'=>$remoteDate]);},
            '*/v1/payments/77'=>function()use(&$refund){return Http::response(['id'=>77,'currency_id'=>'BRL','live_mode'=>false,'status'=>$refund?'refunded':'approved','transaction_amount'=>19.90,'transaction_amount_refunded'=>$refund]);}]);
        // Use a mutable provider date so replay can be tested against the original cycle.
        \App\Services\MercadoSubscriptions::reconcileInvoice('test','qa-invoice',$id);
        $charge=DB::table('saas_charges')->where('subscription_id',$id)->first();
        $this->assertSame($debit->toDateTimeString(),$charge->cycle_started_at);
        $this->getJson('/api/v1/billing/overview')->assertOk()->assertJsonPath('rights_state','paid');
        $remoteDate=$debit->copy()->addHours(1)->toIso8601String();
        try {
            \App\Services\MercadoSubscriptions::reconcileInvoice('test','qa-invoice',$id);
            $this->fail('Uma cobrança conhecida não pode mudar o ciclo.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(409,$e->getStatusCode());
        }
        $this->assertDatabaseHas('saas_charges',['id'=>$charge->id,'paid_until'=>$charge->paid_until]);
        $remoteDate=\Carbon\CarbonImmutable::parse($charge->cycle_started_at,'UTC')->toIso8601String();
        $refund=19.90;
        $result=\App\Services\MercadoSubscriptions::reconcileKnown('test',10);
        $this->assertSame(1,$result['checked']);
        $this->assertDatabaseHas('saas_charges',['id'=>$charge->id,'refunded_cents'=>1990,'paid_until'=>null,'cycle_started_at'=>$debit->toDateTimeString()]);
        $this->getJson('/api/v1/billing/overview')->assertOk()->assertJsonPath('paid_subscription',null)->assertJsonPath('plan.name','Gratuito');
        $this->assertSame(0,\App\Services\MercadoSubscriptions::reconcileKnown('test',10)['selected']);
        $this->assertDatabaseCount('saas_charges',1);
    }

    public function test_google_replacement_preserves_old_contract_and_never_reactivates_old_token(): void
    {
        $tenant=$this->company();
        config()->set('services.native_store.sandbox_enabled',true);
        $account=(string)Str::uuid();
        DB::table('tenants')->where('id',$tenant->id)->update(['store_account_token'=>$account]);
        $plan=DB::table('saas_plans')->insertGetId(['name'=>'QA Google','monthly_cents'=>1990,'annual_cents'=>19900,'google_monthly_sku'=>'qa.monthly','google_monthly_base_plan'=>'monthly','google_annual_sku'=>'qa.annual','google_annual_base_plan'=>'annual']);
        $old='qa-old-token-123';$new='qa-new-token-456';
        $claims=fn($ref,$product,$period,$link)=>['account'=>$account,'product'=>$product,'base_plan'=>$period,'reference'=>$ref,'key'=>hash('sha256','google:'.$ref),'paid_until'=>\Carbon\CarbonImmutable::now()->addDays(5),'status'=>'active','acknowledged'=>true,'linked_reference'=>$link];
        $oldClaims=$claims($old,'qa.monthly','monthly',null);$newClaims=$claims($new,'qa.annual','annual',$old);
        $verifier=\Mockery::mock(\App\Services\NativeStoreVerifier::class);
        $verifier->shouldReceive('verify')->with('google_play',$old)->andReturnUsing(function()use(&$oldClaims){return $oldClaims;});
        $verifier->shouldReceive('verify')->with('google_play',$new)->andReturnUsing(function()use(&$newClaims){return $newClaims;});
        $this->app->instance(\App\Services\NativeStoreVerifier::class,$verifier);
        $url='/api/v1/billing/native/verify';
        $oldId=$this->postJson($url,['channel'=>'google_play','reference'=>$old])->assertOk()->json('data.id');
        $payload=['channel'=>'google_play','reference'=>$new];
        $this->postJson($url,$payload)->assertConflict();
        $this->assertDatabaseCount('saas_subscriptions',1);
        $oldClaims['paid_until']=null;$oldClaims['status']='expired';
        $newId=$this->postJson($url,$payload)->assertOk()->assertJsonPath('data.complete_purchase',true)->json('data.id');
        $this->assertNotSame($newId,$oldId);
        $this->assertDatabaseHas('saas_subscriptions',['id'=>$oldId,'status'=>'superseded','superseded_by_subscription_id'=>$newId,'paid_until'=>null,'contract_cents'=>1990]);
        $this->assertDatabaseHas('saas_subscriptions',['id'=>$newId,'billing_period'=>'annual','contract_cents'=>19900]);
        $this->postJson($url,$payload)->assertOk()->assertJsonPath('data.id',$newId);
        $oldClaims['paid_until']=\Carbon\CarbonImmutable::now()->addDays(20);$oldClaims['status']='active';
        $this->postJson($url,['channel'=>'google_play','reference'=>$old])->assertOk()->assertJsonPath('data.status','superseded')->assertJsonPath('data.complete_purchase',false);
        $this->getJson('/api/v1/billing/overview')->assertOk()->assertJsonPath('paid_subscription.id',$newId);
        $this->assertDatabaseCount('saas_subscriptions',2);
        $this->assertSame(0,app(\App\Services\MvpIntegrity::class)->inspect()['checks']['invalid_native_replacement']);
    }

    public function test_native_store_replay_ownership_and_revocation_in_sandbox(): void
    {
        $tenant=$this->company();
        config()->set('services.native_store.sandbox_enabled',true);
        $account=(string)Str::uuid();
        DB::table('tenants')->where('id',$tenant->id)->update(['store_account_token'=>$account]);
        $plan=DB::table('saas_plans')->insertGetId(['name'=>'Sandbox nativo','monthly_cents'=>1990,'vehicle_limit'=>7,'google_monthly_sku'=>'qa.monthly','google_monthly_base_plan'=>'monthly']);
        $snapshot=collect(\App\Services\NativeStoreBilling::offers('google_play'))->firstWhere('product_id','qa.monthly');
        DB::table('tenants')->where('id',$tenant->id)->update(['store_checkout_snapshot'=>json_encode(['channel'=>'google_play']+$snapshot,JSON_THROW_ON_ERROR),'store_checkout_channel'=>'google_play','store_checkout_until'=>now()->addMinutes(30)]);
        DB::table('saas_plans')->where('id',$plan)->update(['monthly_cents'=>9990,'vehicle_limit'=>99]);
        $this->assertTrue(\App\Services\NativeStoreBilling::unresolvedIntent($tenant->id));
        $this->assertSame('reserved',\App\Services\NativeStoreBilling::catalogFor($tenant->id,'google_play')['checkout_state']);
        DB::table('tenants')->where('id',$tenant->id)->update(['store_checkout_until'=>now()->subMinute()]);
        $this->assertSame('restore_required',\App\Services\NativeStoreBilling::catalogFor($tenant->id,'google_play')['checkout_state']);
        $this->getJson('/api/v1/billing/overview')->assertOk()->assertJsonPath('native_checkout_pending',true)->assertJsonPath('native_checkout_restore_required',true);
        $this->postJson('/api/v1/billing/checkout',['plan_id'=>$plan])->assertConflict();
        $reference='qa-purchase-token';
        $verified=['account'=>$account,'product'=>'qa.monthly','base_plan'=>'monthly','reference'=>$reference,'key'=>hash('sha256','google:'.$reference),
            'paid_until'=>\Carbon\CarbonImmutable::now()->addDays(5),'status'=>'active','acknowledged'=>true,'linked_reference'=>null];
        $verifier=\Mockery::mock(\App\Services\NativeStoreVerifier::class);
        $verifier->shouldReceive('verify')->with('google_play',$reference)->andReturnUsing(function()use(&$verified){return $verified;});
        $this->app->instance(\App\Services\NativeStoreVerifier::class,$verifier);
        $url='/api/v1/billing/native/verify';
        $payload=['channel'=>'google_play','reference'=>$reference];
        $id=$this->postJson($url,$payload)->assertOk()->assertJsonPath('data.complete_purchase',true)->json('data.id');
        $this->postJson($url,$payload)->assertOk()->assertJsonPath('data.id',$id);
        $this->assertDatabaseCount('saas_subscriptions',1);
        $this->assertDatabaseHas('saas_subscriptions',['id'=>$id,'contract_cents'=>1990,'vehicle_limit_snapshot'=>7]);
        $this->assertDatabaseHas('tenants',['id'=>$tenant->id,'store_checkout_snapshot'=>null]);
        $service=app(\App\Services\NativeStoreBilling::class);
        $this->assertSame(1,$service->reconcile(1)['checked']);
        $this->assertSame(0,$service->reconcile(1)['selected']);
        $this->assertDatabaseHas('saas_subscriptions',['id'=>$id,'native_reconcile_outcome'=>'verified']);
        $this->getJson('/api/v1/billing/overview')->assertOk()->assertJsonPath('plan.vehicle_limit',7)->assertJsonPath('paid_subscription.environment','native_test');
        $this->assertNull(\App\Services\CompanyPlan::paid($tenant->id,true)->first());
        $this->postJson('/api/v1/billing/checkout',['plan_id'=>$plan])->assertConflict();
        $verified['account']=(string)Str::uuid();
        $this->postJson($url,$payload)->assertForbidden();
        $verified['account']=$account;$verified['paid_until']=null;$verified['status']='expired';
        $this->postJson($url,$payload)->assertOk()->assertJsonPath('data.complete_purchase',false);
        $this->getJson('/api/v1/billing/overview')->assertOk()->assertJsonPath('paid_subscription',null);
        $this->assertDatabaseHas('saas_subscriptions',['id'=>$id,'status'=>'expired','paid_until'=>null]);
        config()->set('services.native_store.sandbox_enabled',false);
        $this->postJson($url,$payload)->assertStatus(503);
    }

    public function test_abandoned_native_intent_recovery_is_scoped_audited_and_late_receipt_keeps_snapshot(): void
    {
        $tenant=$this->company();
        $owner=User::where('email','billing@example.invalid')->firstOrFail();
        config()->set('services.native_store.sandbox_enabled',true);
        $account=(string)Str::uuid();
        $plan=DB::table('saas_plans')->insertGetId(['name'=>'Recuperação','monthly_cents'=>1990,'vehicle_limit'=>7,'google_monthly_sku'=>'qa.recovery','google_monthly_base_plan'=>'monthly']);
        $snapshot=collect(\App\Services\NativeStoreBilling::offers('google_play'))->firstWhere('product_id','qa.recovery');
        DB::table('tenants')->where('id',$tenant->id)->update(['store_account_token'=>$account,'store_checkout_snapshot'=>json_encode(['channel'=>'google_play']+$snapshot,JSON_THROW_ON_ERROR),'store_checkout_channel'=>'google_play','store_checkout_until'=>now()->addMinute()]);
        $url='/api/v1/billing/native/recovery';
        $this->postJson($url,['confirmed'=>true])->assertConflict();
        DB::table('tenants')->where('id',$tenant->id)->update(['store_checkout_until'=>now()->subMinute()]);
        $this->postJson($url,['confirmed'=>true,'tenant_id'=>999])->assertUnprocessable();
        $id=$this->postJson($url,['confirmed'=>true])->assertOk()->assertJsonPath('data.status','requested')->json('data.id');
        $this->postJson($url,['confirmed'=>true])->assertOk()->assertJsonPath('data.id',$id);
        $this->assertDatabaseCount('native_checkout_recoveries',1);
        $this->getJson('/api/v1/billing/overview')->assertOk()->assertJsonPath('native_recovery.id',$id)->assertJsonPath('native_checkout_pending',true);
        $adminUrl='/api/v1/platform/billing/native/recoveries/'.$id.'/archive';
        $this->postJson($adminUrl,['confirmed'=>true,'reason'=>'Teste sem comprovante','password'=>'Senha&Aleatoria12345'])->assertForbidden();
        request()->attributes->remove('verified_tenant_id');
        $central=Tenant::create(['name'=>'Central','slug'=>'recovery-central','is_active'=>true]);
        $admin=User::factory()->create(['tenant_id'=>$central->id,'password'=>'Senha&Aleatoria12345']);
        $role=\App\Models\Role::query()->firstOrCreate(['slug'=>'platform_admin','tenant_id'=>null],['name'=>'Admin plataforma']);
        $admin->roles()->attach($role->id);
        $this->withAdminMfa($admin);
        $this->getJson('/api/v1/platform/billing/native/recoveries')->assertOk()->assertJsonMissingPath('data.0.account_hash')->assertJsonMissingPath('data.0.snapshot');
        $payload=['confirmed'=>true,'reason'=>'Teste sem comprovante','password'=>'Senha&Aleatoria12345'];
        $this->postJson($adminUrl,array_replace($payload,['password'=>'wrong']))->assertForbidden();
        $this->postJson($adminUrl,$payload)->assertOk()->assertJsonPath('data.status','archived');
        $this->postJson($adminUrl,$payload)->assertOk();
        $this->assertDatabaseHas('tenants',['id'=>$tenant->id,'store_account_token'=>null,'store_checkout_snapshot'=>null]);
        $this->assertDatabaseHas('saas_billing_audits',['actor_id'=>$admin->id,'event'=>'native_recovery_archived','resource_id'=>$id]);
        $this->assertDatabaseCount('saas_subscriptions',0);
        DB::table('saas_plans')->where('id',$plan)->update(['monthly_cents'=>9990,'vehicle_limit'=>99]);
        $reference='late-recovery-token';
        $verified=['account'=>$account,'product'=>'qa.recovery','base_plan'=>'monthly','reference'=>$reference,'key'=>hash('sha256','google:'.$reference),'paid_until'=>\Carbon\CarbonImmutable::now()->addDays(5),'status'=>'active','acknowledged'=>true,'linked_reference'=>null];
        $verifier=\Mockery::mock(\App\Services\NativeStoreVerifier::class);
        $verifier->shouldReceive('verify')->with('google_play',$reference)->andReturn($verified);
        $this->app->instance(\App\Services\NativeStoreVerifier::class,$verifier);
        request()->attributes->remove('verified_tenant_id');
        $this->withToken(auth('api')->login($owner));
        // A newer intent must survive a late receipt even if the catalog reused the same SKU.
        $next=(string)Str::uuid();
        $newSnapshot=collect(\App\Services\NativeStoreBilling::offers('google_play'))->firstWhere('product_id','qa.recovery');
        DB::table('tenants')->where('id',$tenant->id)->update(['store_account_token'=>$next,'store_checkout_snapshot'=>json_encode(['channel'=>'google_play']+$newSnapshot,JSON_THROW_ON_ERROR),'store_checkout_channel'=>'google_play','store_checkout_until'=>now()->subMinute()]);
        $sub=$this->postJson('/api/v1/billing/native/verify',['channel'=>'google_play','reference'=>$reference])->assertOk()->assertJsonPath('data.complete_purchase',false)->assertJsonPath('data.status','conflict')->json('data.id');
        $this->assertDatabaseHas('tenants',['id'=>$tenant->id,'store_account_token'=>$next]);
        $this->assertNotNull(DB::table('tenants')->where('id',$tenant->id)->value('store_checkout_snapshot'));
        $second=$this->postJson($url,['confirmed'=>true])->assertOk()->json('data.id');
        request()->attributes->remove('verified_tenant_id');
        $this->withAdminMfa($admin);
        $this->postJson('/api/v1/platform/billing/native/recoveries/'.$second.'/archive',$payload)->assertOk()->assertJsonPath('data.status','archived');
        request()->attributes->remove('verified_tenant_id');
        $this->withToken(auth('api')->login($owner));
        $this->postJson('/api/v1/billing/native/verify',['channel'=>'google_play','reference'=>$reference])->assertOk()->assertJsonPath('data.complete_purchase',true)->assertJsonPath('data.id',$sub);
        $this->postJson('/api/v1/billing/native/verify',['channel'=>'google_play','reference'=>$reference])->assertOk()->assertJsonPath('data.id',$sub);
        $this->assertDatabaseHas('saas_subscriptions',['id'=>$sub,'tenant_id'=>$tenant->id,'contract_cents'=>1990,'vehicle_limit_snapshot'=>7]);
        $this->assertDatabaseCount('saas_subscriptions',1);
    }

    public function test_checkout_pause_and_price_confirmation_do_not_create_subscription(): void
    {
        $this->company();$plan=DB::table('saas_plans')->insertGetId(['name'=>'Pago','monthly_cents'=>1990]);
        DB::table('saas_commercial_settings')->where('id',1)->update(['checkout_enabled'=>false]);
        $this->postJson('/api/v1/billing/checkout',['plan_id'=>$plan])->assertStatus(503);
        DB::table('saas_commercial_settings')->where('id',1)->update(['checkout_enabled'=>true]);
        $this->postJson('/api/v1/billing/checkout',['plan_id'=>$plan,'expected_monthly_cents'=>999])->assertConflict();
        $this->postJson('/api/v1/billing/checkout',['plan_id'=>$plan,'resume'=>true])->assertConflict();
        $this->assertDatabaseCount('saas_subscriptions',0);
    }

    public function test_commercial_settings_require_global_operator_and_allow_authenticated_admin_without_prompt(): void
    {
        $this->company();
        $this->putJson('/api/v1/platform/billing/settings',['checkout_enabled'=>false,'password'=>'Senha&Aleatoria12345','reason'=>'Manutenção preventiva'])->assertForbidden();
        request()->attributes->remove('verified_tenant_id');
        $tenant=Tenant::create(['name'=>'Central comercial','slug'=>'central-commercial-test','is_active'=>true]);
        $admin=User::factory()->create(['tenant_id'=>$tenant->id,'password'=>'Senha&Aleatoria12345']);
        $role=\App\Models\Role::query()->firstOrCreate(['slug'=>'platform_admin','tenant_id'=>null],['name'=>'Admin plataforma']);
        $admin->roles()->attach($role->id);
        $this->withAdminMfa($admin);
        $this->putJson('/api/v1/platform/billing/settings',['checkout_enabled'=>false])->assertOk()->assertJsonPath('checkout_enabled',false);
        $this->putJson('/api/v1/platform/billing/settings',['checkout_enabled'=>false,'password'=>'wrong','reason'=>'Manutenção preventiva'])->assertForbidden();
        $this->putJson('/api/v1/platform/billing/settings',['checkout_enabled'=>false,'password'=>'Senha&Aleatoria12345','reason'=>'Manutenção preventiva'])->assertOk()->assertJsonPath('checkout_enabled',false);
        $this->getJson('/api/v1/platform/billing/audit')->assertOk()->assertJsonPath('data.0.event','checkout_availability_changed');
        $this->assertDatabaseHas('saas_billing_audits',['actor_id'=>$admin->id,'event'=>'checkout_availability_changed']);
    }

    public function test_only_verified_charge_unlocks_plan_and_replay_does_not_extend_it(): void
    {
        $tenant=$this->company();
        $id=(string)Str::uuid();
        $plan=DB::table('saas_plans')->insertGetId(['name'=>'Pago','monthly_cents'=>1990]);
        DB::table('saas_subscriptions')->insert(['tenant_id'=>$tenant->id,'id'=>$id,'plan_id'=>$plan,
            'monthly_cents'=>1990,'environment'=>'test','provider_id'=>'agreement','status'=>'authorized','created_at'=>now(),'updated_at'=>now()]);
        DB::table('saas_gateways')->where('environment','test')->update(['token'=>Crypt::encryptString('fake'),'secret'=>Crypt::encryptString('secret'),'active'=>true]);
        $this->getJson('/api/v1/billing/overview')->assertJsonPath('plan.name','Gratuito');
        $url='/api/v1/billing/notifications/test?data.id=123';
        $this->postJson($url,['type'=>'subscription_authorized_payment'])->assertForbidden();
        Http::fake(['*/authorized_payments/123'=>Http::response(['preapproval_id'=>'agreement','payment'=>['id'=>77],'debit_date'=>now()->toIso8601String()]),
            '*/v1/payments/77'=>Http::response(['id'=>77,'currency_id'=>'BRL','live_mode'=>false,'status'=>'approved','transaction_amount'=>19.90])]);
        $ts=(string)time();
        $sig=hash_hmac('sha256',"id:123;request-id:test;ts:{$ts};",'secret');
        $headers=['x-request-id'=>'test','x-signature'=>"ts={$ts},v1={$sig}"];
        $this->postJson($url,['type'=>'subscription_authorized_payment'],$headers)->assertNoContent();
        $until=DB::table('saas_subscriptions')->where('id',$id)->value('paid_until');
        $this->postJson($url,['type'=>'subscription_authorized_payment'],$headers)->assertNoContent();
        $this->assertDatabaseCount('saas_charges',1);
        $this->assertDatabaseHas('saas_subscriptions',['id'=>$id,'paid_until'=>$until]);
        $this->getJson('/api/v1/billing/overview')->assertJsonPath('plan.name','Pago');
    }

    private function withAdminMfa(User $admin): void
    {
        $jwt = auth('api')->login($admin);
        $token = bin2hex(random_bytes(32));
        \Illuminate\Support\Facades\DB::table('platform_mfa_grants')->insert([
            'token_hash' => hash('sha256', $token), 'user_id' => $admin->id, 'jwt_hash' => hash('sha256', $jwt),
            'expires_at' => now()->addMinutes(30), 'created_at' => now(),
        ]);
        $this->withToken($jwt)->withHeader('X-Platform-MFA', $token);
    }
}
