<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class WebhookDeliveryMetrics
{
    public static function record(string $environment, string $kind, string $outcome): void
    {
        if (! in_array($environment, ['production', 'test'], true)
            || ! in_array($kind, ['subscription_preapproval', 'subscription_authorized_payment', 'payment', 'other'], true)
            || ! in_array($outcome, ['handled', 'failed', 'ignored'], true)) {
            return;
        }

        // Observability cannot change the result of a billing operation.
        try {
            $now = now();
            $key = ['day' => $now->toDateString(), 'environment' => $environment, 'kind' => $kind, 'outcome' => $outcome];
            DB::transaction(function () use ($key, $now): void {
                DB::table('billing_webhook_daily_metrics')->insertOrIgnore($key + ['deliveries' => 0]);
                DB::table('billing_webhook_daily_metrics')->where($key)->increment('deliveries', 1, ['last_seen_at' => $now]);
            }, 3);
        } catch (\Throwable) {
            // Do not log exception details, provider IDs, headers or payloads.
            Log::warning('billing_webhook_metrics_unavailable');
        }
    }
}
