<?php

namespace Tests\Feature;

use App\Services\NativeStoreEvents;
use App\Services\NativeStoreNotificationAuth;
use App\Services\NativeStoreVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Tests\TestCase;

final class NativeStoreEventsTest extends TestCase
{
    use RefreshDatabase;
    public function test_disabled_ingress_and_deduplicated_encrypted_inbox(): void {
        $this->postJson('/api/v1/billing/native/notifications/apple',['signedPayload'=>'invalid'])->assertStatus(503);
        NativeStoreEvents::accept('google_play','message-1','first-reference');
        NativeStoreEvents::accept('google_play','message-1','second-reference');
        $this->assertDatabaseCount('native_store_events',1);
        $row=DB::table('native_store_events')->first();
        $this->assertSame('first-reference',Crypt::decryptString($row->reference_ciphertext));
        $this->assertNotSame('first-reference',$row->reference_ciphertext);
        $this->assertSame(hash('sha256','message-1'),$row->event_hash);
    }
    public function test_unlinked_event_retries_and_stops_without_granting_rights(): void {
        config()->set('services.native_store.sandbox_enabled',true);
        config()->set('services.native_store.notifications_enabled',true);
        $account=(string)Str::uuid();
        $tenant=\App\Models\Tenant::create(['name'=>'Eventos','slug'=>'native-events-test','is_active'=>true]);
        $verifier=\Mockery::mock(NativeStoreVerifier::class);
        $verifier->shouldReceive('verify')->with('google_play','first-reference')->twice()->andReturn(['account'=>$account]);
        $this->app->instance(NativeStoreVerifier::class,$verifier);
        NativeStoreEvents::accept('google_play','message-1','first-reference');
        $service=app(NativeStoreEvents::class);
        $this->assertSame(1,$service->drain()['retry']);
        $this->assertSame(0,$service->drain()['selected']);
        DB::table('native_store_events')->update(['attempts'=>7,'available_at'=>now()->subMinute()]);
        $this->assertSame(1,$service->drain()['dead']);
        $this->assertSame(0,$service->drain()['selected']);
        $this->assertDatabaseHas('native_store_events',['status'=>'dead','attempts'=>8]);
        $this->assertDatabaseCount('saas_subscriptions',0);
    }
    public function test_verified_events_reconcile_snapshot_then_revoke_without_duplicate_contract(): void {
        config()->set('services.native_store.sandbox_enabled',true);
        config()->set('services.native_store.notifications_enabled',true);
        $tenant=\App\Models\Tenant::create(['name'=>'Eventos válidos','slug'=>'native-events-valid','is_active'=>true]);
        $other=\App\Models\Tenant::create(['name'=>'Outro espaço','slug'=>'native-events-other','is_active'=>true]);
        $account=(string)Str::uuid();
        $plan=DB::table('saas_plans')->insertGetId(['name'=>'Sandbox','monthly_cents'=>1990,'vehicle_limit'=>7,'google_monthly_sku'=>'qa.events','google_monthly_base_plan'=>'monthly']);
        $offer=collect(\App\Services\NativeStoreBilling::offers('google_play'))->firstWhere('product_id','qa.events');
        $this->assertNotNull($offer);
        DB::table('tenants')->where('id',$tenant->id)->update(['store_account_token'=>$account,'store_checkout_snapshot'=>json_encode(['channel'=>'google_play']+$offer,JSON_THROW_ON_ERROR),'store_checkout_channel'=>'google_play','store_checkout_until'=>now()->addMinutes(30)]);
        DB::table('saas_plans')->where('id',$plan)->update(['monthly_cents'=>9990,'vehicle_limit'=>99]);
        $reference='verified-event-token';
        $verified=['account'=>$account,'product'=>'qa.events','base_plan'=>'monthly','reference'=>$reference,'key'=>hash('sha256','google:'.$reference),
            'paid_until'=>\Carbon\CarbonImmutable::now()->addDays(5),'status'=>'active','acknowledged'=>true,'linked_reference'=>null];
        $verifier=\Mockery::mock(NativeStoreVerifier::class);
        $verifier->shouldReceive('verify')->with('google_play',$reference)->times(4)->andReturnUsing(function()use(&$verified){return $verified;});
        $this->app->instance(NativeStoreVerifier::class,$verifier);
        NativeStoreEvents::accept('google_play','event-1',$reference);
        NativeStoreEvents::accept('google_play','event-1',$reference);
        $service=app(NativeStoreEvents::class);
        $this->assertSame(1,$service->drain()['processed']);
        $this->assertDatabaseHas('saas_subscriptions',['tenant_id'=>$tenant->id,'contract_cents'=>1990,'vehicle_limit_snapshot'=>7,'status'=>'active']);
        $this->assertDatabaseMissing('saas_subscriptions',['tenant_id'=>$other->id]);
        $this->assertDatabaseHas('native_store_events',['status'=>'processed','reference_ciphertext'=>null]);
        $this->assertDatabaseHas('tenants',['id'=>$tenant->id,'store_checkout_snapshot'=>null]);
        $verified['status']='expired';$verified['paid_until']=null;
        NativeStoreEvents::accept('google_play','event-2',$reference);
        $this->assertSame(1,$service->drain()['processed']);
        $this->assertDatabaseCount('saas_subscriptions',1);
        $this->assertDatabaseHas('saas_subscriptions',['tenant_id'=>$tenant->id,'status'=>'expired','paid_until'=>null]);
        $this->assertSame(2,NativeStoreEvents::metrics()['google_play']['processed']);
    }

    public function test_google_signed_push_rejects_wrong_audience_and_deduplicates_delivery(): void {
        config()->set('services.native_store.sandbox_enabled',true);
        config()->set('services.native_store.notifications_enabled',true);
        config()->set('services.native_store.google_package','br.test.events');
        config()->set('services.native_store.google_credentials_path',__FILE__);
        config()->set('services.native_store.google_push_audience','https://example.invalid/push');
        config()->set('services.native_store.google_push_email','push@example.invalid');
        config()->set('services.native_store.google_push_subject','123456789');
        config()->set('services.native_store.google_push_subscription','projects/test/subscriptions/events');
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        $this->assertNotFalse($key);
        $details=openssl_pkey_get_details($key);
        \Illuminate\Support\Facades\Http::fake(['https://www.googleapis.com/oauth2/v1/certs'=>\Illuminate\Support\Facades\Http::response(['test-key'=>$details['key']])]);
        $b64=fn($v)=>rtrim(strtr(base64_encode($v),'+/','-_'),'=');
        $make=function($aud)use($key,$b64){
            $h=$b64(json_encode(['alg'=>'RS256','kid'=>'test-key'],JSON_THROW_ON_ERROR));
            $p=$b64(json_encode(['iss'=>'https://accounts.google.com','aud'=>$aud,'email'=>'push@example.invalid','email_verified'=>true,'sub'=>'123456789','iat'=>time(),'exp'=>time()+1800],JSON_THROW_ON_ERROR));
            openssl_sign($h.'.'.$p,$sig,$key,OPENSSL_ALGO_SHA256);
            return $h.'.'.$p.'.'.$b64($sig);
        };
        $payload=['subscription'=>'projects/test/subscriptions/events','message'=>['messageId'=>'12345','data'=>base64_encode(json_encode(['packageName'=>'br.test.events','subscriptionNotification'=>['purchaseToken'=>'verified-event-token']],JSON_THROW_ON_ERROR))]];
        $url='/api/v1/billing/native/notifications/google-play';
        $this->withToken($make('wrong'))->postJson($url,$payload)->assertUnauthorized();
        $this->assertDatabaseCount('native_store_events',0);
        $this->withToken($make('https://example.invalid/push'))->postJson($url,$payload)->assertNoContent();
        $this->postJson($url,$payload)->assertNoContent();
        $this->assertDatabaseCount('native_store_events',1);
        $this->assertDatabaseCount('saas_subscriptions',0);
    }

    public function test_google_auth_rejects_unconfigured_or_unsigned_token(): void {
        $auth=app(NativeStoreNotificationAuth::class);
        config()->set('services.native_store.google_push_audience','https://example.invalid/push');
        config()->set('services.native_store.google_push_email','push@example.invalid');
        config()->set('services.native_store.google_push_subject','123456789');
        try{$auth->google('bad.token');$this->fail('JWT inválido aceito');}
        catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){$this->assertSame(401,$e->getStatusCode());}
    }
}
