<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\WorkspacePilot;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PlatformHealthController extends Controller
{
    private function check(callable $fn): array
    {
        try {
            return $fn();
        } catch (\Throwable) {
            return ['status' => 'unavailable'];
        }
    }

    public function show(): JsonResponse
    {
        $db = $this->check(function (): array {
            DB::select('SELECT 1');

            return ['status' => 'available'];
        });
        $queue = $this->check(function (): array {
            $connection = config('queue.default');
            $driver = config("queue.connections.$connection.driver");
            if ($driver !== 'database') {
                return ['status' => 'not_monitored', 'worker_health' => 'unknown'];
            }
            $config = config("queue.connections.$connection");
            $jobs = DB::connection($config['connection'] ?? null)->table($config['table'])->where('queue', $config['queue']);
            $now = now()->timestamp;
            $available = (clone $jobs)->whereNull('reserved_at')->where('available_at', '<=', $now);
            $oldest = (clone $available)->min('available_at');

            return ['status' => 'observed', 'worker_health' => 'unknown',
                'ready_jobs' => (clone $available)->count(),
                'reserved_jobs' => (clone $jobs)->whereNotNull('reserved_at')->count(),
                'delayed_jobs' => (clone $jobs)->whereNull('reserved_at')->where('available_at', '>', $now)->count(),
                'oldest_ready_seconds' => $oldest === null ? null : max(0, $now - (int) $oldest)];
        });
        $failed = $this->check(function (): array {
            if (! in_array(config('queue.failed.driver'), ['database', 'database-uuids'], true)) {
                return ['status' => 'not_monitored'];
            }
            $q = DB::connection(config('queue.failed.database'))->table(config('queue.failed.table'));

            return ['status' => 'observed', 'total' => (clone $q)->count(),
                'last_24h' => (clone $q)->where('failed_at', '>=', now()->subDay())->count()];
        });
        $webhooks = $this->check(function (): array {
            $rows = DB::table('billing_webhook_daily_metrics')->where('day', '>=', now()->subDays(6)->toDateString())
                ->select('environment', 'outcome')->selectRaw('SUM(deliveries) as deliveries, MAX(last_seen_at) as last_seen_at')
                ->groupBy('environment', 'outcome')->get();
            $result = [];
            foreach (['production', 'test'] as $env) {
                $counts = $rows->where('environment', $env)->keyBy('outcome');
                $result[$env] = ['handled' => (int) ($counts->get('handled')?->deliveries ?? 0),
                    'failed' => (int) ($counts->get('failed')?->deliveries ?? 0),
                    'ignored' => (int) ($counts->get('ignored')?->deliveries ?? 0),
                    'last_seen_at' => $counts->max('last_seen_at'),
                    'observed' => $counts->isNotEmpty()];
            }

            return ['status' => 'observed', 'days' => 7, 'environments' => $result];
        });
        $flags = $this->check(function (): array {
            $setting = DB::table('saas_commercial_settings')->where('id', 1)->first(['checkout_enabled']);
            return ['status' => 'observed',
                'checkout_enabled' => $setting ? (bool) $setting->checkout_enabled : null,
                'workspace_pilot_enabled' => WorkspacePilot::enabled(),
                'workspace_membership_required' => (bool) config('auth.require_workspace_membership'),
                'global_mfa_required' => (bool) config('auth.platform_mfa_required')];
        });
        $fcm = $this->check(function (): array {
            return ['status'=>'observed','enabled'=>(bool)config('services.fcm.enabled'),
                'configured'=>\App\Services\FcmPushDelivery::configured(),
                'registered_unexpired'=>DB::table('fcm_devices')->whereNull('revoked_at')->where('expires_at','>',now())->count(),
                'delivery_verified'=>false];
        });
        $native=$this->check(function():array {
            if(!\App\Services\NativeStoreBilling::enabled())return ['status'=>'not_monitored','enabled'=>false];
            $q=DB::table('saas_subscriptions')->where('environment','native_test')->whereNull('superseded_by_subscription_id')->whereNotNull('store_reference_ciphertext');
            return ['status'=>'observed','enabled'=>true,'contracts'=>(clone $q)->count(),'unresolved_intents'=>DB::table('tenants')->whereNotNull('store_checkout_snapshot')->count(),'expired_intents'=>DB::table('tenants')->whereNotNull('store_checkout_snapshot')->where(fn($q)=>$q->whereNull('store_checkout_until')->orWhere('store_checkout_until','<=',now()))->count(),'failed'=>(clone $q)->where('native_reconcile_outcome','failed')->count(),'claimed'=>(clone $q)->where('native_reconcile_outcome','claimed')->where('native_reconcile_attempted_at','>',now()->subMinutes(15))->count(),'last_attempt'=>(clone $q)->max('native_reconcile_attempted_at')];
        });
        $nativeEvents=$this->check(fn()=>['status'=>'observed']+\App\Services\NativeStoreEvents::metrics());
        $integrity = $this->check(fn (): array => app(\App\Services\MvpIntegrity::class)->inspect());
        $alerts = [];
        if(($nativeEvents['enabled']??false)&&(($nativeEvents['apple']['dead']??0)+($nativeEvents['google_play']['dead']??0)>0))$alerts[]='native_store_events_dead';
        if (($integrity['violations'] ?? 0) > 0) $alerts[] = 'mvp_integrity_violations';
        if (($fcm['enabled'] ?? false) && !($fcm['configured'] ?? false)) $alerts[] = 'fcm_configuration_missing';
        if (($queue['oldest_ready_seconds'] ?? 0) >= 300) $alerts[] = 'queue_backlog';
        if (($failed['last_24h'] ?? 0) > 0) $alerts[] = 'failed_jobs';
        if (($webhooks['environments']['production']['failed'] ?? 0) > 0) $alerts[] = 'production_webhook_failures';
        foreach (['database' => $db, 'queue' => $queue, 'failed_jobs' => $failed, 'webhooks' => $webhooks, 'flags' => $flags, 'fcm' => $fcm, 'native_reconciliation'=>$native, 'native_store_events'=>$nativeEvents, 'integrity' => $integrity] as $name => $check) {
            if ($check['status'] === 'unavailable') $alerts[] = $name.'_unavailable';
        }

        return response()->json(['data' => ['as_of' => now()->toIso8601String(), 'database' => $db,
            'queue' => $queue, 'failed_jobs' => $failed, 'webhooks' => $webhooks,
            'flags' => $flags, 'fcm' => $fcm, 'native_reconciliation'=>$native, 'native_store_events'=>$nativeEvents, 'integrity' => $integrity, 'alerts' => $alerts]])->header('Cache-Control', 'no-store, private');
    }
}
