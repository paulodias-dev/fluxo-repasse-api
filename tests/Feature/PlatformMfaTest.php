<?php
namespace Tests\Feature;
use App\Models\User;
use App\Models\Role;
use App\Services\PlatformMfa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PlatformMfaTest extends TestCase {
 use RefreshDatabase;
 private function operator():array {
    request()->attributes->remove('verified_tenant_id');
    $u=User::factory()->create(['password'=>'Strong-Operator-123!']);
    $r=Role::query()->firstOrCreate(['slug'=>'platform_admin','tenant_id'=>null],['name'=>'Admin plataforma']);
    $u->roles()->attach($r->id);return [$u,auth('api')->login($u)];
 }
 public function test_totp_vectors_and_replay():void {
    $key='12345678901234567890';
    $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ',PlatformMfa::encode($key));
    $this->assertSame('287082',PlatformMfa::code($key,1));
    $this->assertSame(1,PlatformMfa::matchingCounter($key,'287082',null,59));
    $this->assertNull(PlatformMfa::matchingCounter($key,'287082',1,59));
 }
 public function test_required_enrollment_session_binding_and_single_use_recovery():void {
    config()->set('auth.platform_mfa_required',true);
    [$u,$jwt]=$this->operator();$this->withToken($jwt);
    $this->getJson('/api/v1/platform/plans')->assertForbidden()->assertJsonPath('code','platform_mfa_required');
    $this->postJson('/api/v1/platform/mfa/enroll',['password'=>'wrong'])->assertForbidden();
    $this->postJson('/api/v1/platform/mfa/enroll',['password'=>'Strong-Operator-123!'])->assertOk()->assertJsonPath('digits',6);
    $row=DB::table('platform_mfa_credentials')->where('user_id',$u->id)->first();
    $code=PlatformMfa::code(PlatformMfa::decrypt($row),intdiv(time(),30));
    $grant=$this->postJson('/api/v1/platform/mfa/confirm',['code'=>$code])->assertOk()->assertJsonCount(8,'recovery_codes')->json();
    $this->withHeader('X-Platform-MFA',$grant['mfa_token'])->getJson('/api/v1/platform/plans')->assertOk();
    $this->postJson('/api/v1/platform/mfa/unlock',['code'=>$code])->assertUnprocessable();
    $this->postJson('/api/v1/platform/mfa/lock')->assertNoContent();
    $this->getJson('/api/v1/platform/plans')->assertForbidden();
    $next=$this->postJson('/api/v1/platform/mfa/unlock',['code'=>$grant['recovery_codes'][0]])->assertOk()->json('mfa_token');
    $this->postJson('/api/v1/platform/mfa/unlock',['code'=>$grant['recovery_codes'][0]])->assertUnprocessable();
    [, $other]=$this->operator();
    $this->withToken($other)->withHeader('X-Platform-MFA',$next)->getJson('/api/v1/platform/plans')->assertForbidden();
 }
 public function test_optional_rollout_allows_authenticated_admin_to_save_plan_without_password_or_reason():void {
    config()->set('auth.platform_mfa_required',false);
    [, $jwt]=$this->operator();$this->withToken($jwt);
    $plan=DB::table('saas_plans')->insertGetId(['name'=>'Plano QA','monthly_cents'=>1000,'available'=>true]);
    $this->putJson('/api/v1/platform/plans/'.$plan,[
        'name'=>'Plano atualizado','monthly_cents'=>1500,'annual_cents'=>null,
        'vehicle_limit'=>10,'photo_limit'=>20,'available'=>false,
    ])->assertOk()->assertJsonPath('name','Plano atualizado');
    $this->assertDatabaseHas('saas_plans',['id'=>$plan,'monthly_cents'=>1500,'available'=>false]);
    $this->assertDatabaseHas('saas_billing_audits',['event'=>'plan_saved','resource_id'=>(string)$plan,'reason'=>'Alteração de plano pelo administrador autenticado.']);
 }
 public function test_lookup_catalog_allows_authenticated_admin_without_password_or_reason():void {
    config()->set('auth.platform_mfa_required',false);
    [, $jwt]=$this->operator();$this->withToken($jwt);
    $provider=DB::table('lookup_providers')->where('code','placaefipe')->firstOrFail();
    $this->putJson('/api/v1/platform/lookup/providers/placaefipe',[
        'base_url'=>$provider->base_url,'enabled'=>true,'low_balance_units'=>'0',
    ])->assertOk()
      ->assertJsonPath('data.code','placaefipe')
      ->assertJsonPath('data.base_url','https://api.placafipe.com.br');
    $this->assertDatabaseHas('saas_billing_audits',['event'=>'lookup_provider_saved','resource_id'=>'placaefipe','reason'=>'Alteração de consultas pelo administrador autenticado.']);
 }
 public function test_placafipe_balance_sync_uses_getquotas_and_persists_remaining_units():void {
    config()->set('auth.platform_mfa_required',false);
    [, $jwt]=$this->operator();$this->withToken($jwt);
    DB::table('lookup_providers')->where('code','placaefipe')->update([
        'base_url'=>'https://api.placaefipe.com.br/v1/placas',
        'token_ciphertext'=>Crypt::encryptString('provider-token'),
        'enabled'=>true,
    ]);
    Http::fake(['https://api.placafipe.com.br/getquotas'=>Http::response([
        'codigo'=>1,'limite_diario'=>185,'uso_diario'=>'10',
    ])]);
    $response=$this->postJson('/api/v1/platform/lookup/providers/placaefipe/balance',[])
        ->assertOk()->assertJsonPath('data.base_url','https://api.placafipe.com.br');
    $this->assertSame(175.0,(float)$response->json('data.balance_units'));
    $this->assertDatabaseHas('saas_billing_audits',['event'=>'lookup_provider_balance_synced','resource_id'=>'placaefipe']);
    Http::assertSent(fn($request):bool=>$request->method()==='POST'
        && $request->url()==='https://api.placafipe.com.br/getquotas'
        && $request->data()===['token'=>'provider-token']);
 }
 public function test_lookup_product_applies_provider_route_without_technical_endpoint_input():void {
    config()->set('auth.platform_mfa_required',false);
    [, $jwt]=$this->operator();$this->withToken($jwt);
    $product=DB::table('lookup_products')->where('code','plate_registration')->firstOrFail();
    $payload=[
        'name'=>$product->name,
        'description'=>$product->description,
        'provider_code'=>$product->provider_code,
        'enabled'=>(bool)$product->enabled,
        'user_visible'=>(bool)$product->user_visible,
        'free_allowed'=>(bool)$product->free_allowed,
        'charge_on_not_found'=>(bool)$product->charge_on_not_found,
        'provider_cost_cents'=>$product->provider_cost_cents,
        'sale_price_cents'=>(int)$product->sale_price_cents,
        'cache_ttl_minutes'=>(int)$product->cache_ttl_minutes,
        'sort_order'=>(int)$product->sort_order,
    ];
    $this->putJson('/api/v1/platform/lookup/products/plate_registration',$payload)
        ->assertOk()->assertJsonPath('data.endpoint','/{value}');
    $payload['provider_code']='puxaplaca';
    $payload['enabled']=false;
    $this->putJson('/api/v1/platform/lookup/products/plate_registration',$payload)
        ->assertOk()->assertJsonPath('data.endpoint','/consulta/{value}');
 }
 public function test_lookup_entitlement_can_be_activated_without_password_or_reason():void {
    config()->set('auth.platform_mfa_required',false);
    [, $jwt]=$this->operator();$this->withToken($jwt);
    $plan=DB::table('saas_plans')->orderBy('id')->firstOrFail();
    $this->putJson('/api/v1/platform/lookup/plans/'.$plan->id.'/products/plate_registration',[
        'enabled'=>true,'included_units'=>10,'renewal_period'=>'lifetime',
    ])->assertOk()->assertJsonPath('data.enabled',1);
    $this->assertDatabaseHas('lookup_plan_entitlements',[
        'plan_id'=>$plan->id,'product_code'=>'plate_registration','enabled'=>true,'included_units'=>10,
    ]);
 }
 public function test_lookup_catalog_reports_economics_and_audit_is_paginated():void {
    config()->set('auth.platform_mfa_required',false);
    [, $jwt]=$this->operator();$this->withToken($jwt);
    $provider=DB::table('lookup_providers')->where('code','placaefipe')->firstOrFail();
    $this->putJson('/api/v1/platform/lookup/providers/placaefipe',[
        'base_url'=>$provider->base_url,'token'=>'qa-provider-token','enabled'=>true,
        'low_balance_units'=>'0',
    ])->assertOk()->assertJsonMissingPath('data.unit_cost_cents');
    $product=DB::table('lookup_products')->where('code','plate_registration')->firstOrFail();
    $this->putJson('/api/v1/platform/lookup/products/plate_registration',[
        'name'=>$product->name,'description'=>$product->description,'provider_code'=>'placaefipe',
        'endpoint'=>'{value}','enabled'=>true,'user_visible'=>true,'free_allowed'=>true,
        'charge_on_not_found'=>false,'provider_cost_cents'=>4,'sale_price_cents'=>900,
        'cache_ttl_minutes'=>360,'sort_order'=>$product->sort_order,
    ])->assertOk()->assertJsonPath('data.provider_cost_cents',4)->assertJsonPath('data.margin_cents',896)->assertJsonPath('data.margin_percent',99.56);
    $this->getJson('/api/v1/platform/lookup/config')->assertOk()
        ->assertJsonPath('products.0.provider_cost_cents',4);
    $this->getJson('/api/v1/platform/lookup/audit')->assertOk()
        ->assertJsonStructure(['current_page','data']);
 }
}
