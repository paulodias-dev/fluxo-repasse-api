<?php

namespace Tests\Feature;

use App\Services\NativeStoreEvents;
use App\Services\NativeStoreNotificationAuth;
use App\Services\NativeStoreVerifier;
use App\Services\NativeStoreBilling;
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
    public function test_google_auth_rejects_unconfigured_or_unsigned_token(): void {
        $auth=app(NativeStoreNotificationAuth::class);
        config()->set('services.native_store.google_push_audience','https://example.invalid/push');
        config()->set('services.native_store.google_push_email','push@example.invalid');
        config()->set('services.native_store.google_push_subject','123456789');
        try{$auth->google('bad.token');$this->fail('JWT inválido aceito');}
        catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){$this->assertSame(401,$e->getStatusCode());}
    }
}
