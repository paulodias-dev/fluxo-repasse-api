<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PlatformPendingSignals
{
    public const KINDS = ['idle_company', 'conversion', 'vehicle_quota', 'photo_quota', 'subscription_expiring', 'charge_pending', 'webhook_failure'];

    /** Live signals only; no customer documents, message bodies or gateway payloads. */
    public static function live(string $environment): Builder
    {
        $account = PlatformCommercialConsole::accounts();
        $idle = PlatformCommercialConsole::segment(clone $account, 'idle')
            ->selectRaw("'idle_company' AS kind, 'platform' AS environment, CAST(id AS CHAR) AS resource_id, id AS company_id, name AS company_name, COALESCE(last_activity, created_at) AS source_at, 2 AS severity, NULL AS quantity, NULL AS limit_value");
        $conversion = PlatformCommercialConsole::segment(clone $account, 'conversion')
            ->selectRaw("'conversion' AS kind, 'platform' AS environment, CAST(id AS CHAR) AS resource_id, id AS company_id, name AS company_name, last_activity AS source_at, 1 AS severity, NULL AS quantity, NULL AS limit_value");
        $vehicle = (clone $account)->where('is_active', true)->whereNotNull('vehicle_limit')->whereColumn('vehicles_used', '>=', 'vehicle_limit')
            ->selectRaw("'vehicle_quota' AS kind, 'platform' AS environment, CAST(id AS CHAR) AS resource_id, id AS company_id, name AS company_name, created_at AS source_at, 2 AS severity, vehicles_used AS quantity, vehicle_limit AS limit_value");
        $photo = (clone $account)->where('is_active', true)->whereNotNull('photo_limit')->whereColumn('max_photos_used', '>=', 'photo_limit')
            ->selectRaw("'photo_quota' AS kind, 'platform' AS environment, CAST(id AS CHAR) AS resource_id, id AS company_id, name AS company_name, created_at AS source_at, 2 AS severity, max_photos_used AS quantity, photo_limit AS limit_value");
        $expiring = PlatformCommercialConsole::recurring($environment)->where('s.paid_until', '<=', now()->addDays(7))
            ->selectRaw("'subscription_expiring' AS kind, s.environment, s.id AS resource_id, t.id AS company_id, t.name AS company_name, s.paid_until AS source_at, 2 AS severity, NULL AS quantity, NULL AS limit_value");
        $pending = DB::table('saas_charges as c')->join('tenants as t', 't.id', '=', 'c.tenant_id')
            ->where('c.environment', $environment)->whereIn('c.status', ['pending', 'in_process'])->where('c.created_at', '<=', now()->subDay())
            ->selectRaw("'charge_pending' AS kind, c.environment, CAST(c.id AS CHAR) AS resource_id, t.id AS company_id, t.name AS company_name, c.created_at AS source_at, 3 AS severity, NULL AS quantity, NULL AS limit_value");
        $webhook = DB::table('billing_webhook_daily_metrics')->where('environment', $environment)->where('outcome', 'failed')
            ->where('day', '>=', now()->subDays(6)->toDateString())->where('deliveries', '>', 0)
            ->groupBy('environment', 'day')
            ->selectRaw("'webhook_failure' AS kind, environment, CAST(day AS CHAR) AS resource_id, NULL AS company_id, NULL AS company_name, MAX(last_seen_at) AS source_at, 3 AS severity, SUM(deliveries) AS quantity, NULL AS limit_value");

        return DB::query()->fromSub($idle->unionAll($conversion)->unionAll($vehicle)->unionAll($photo)->unionAll($expiring)->unionAll($pending)->unionAll($webhook), 'signals');
    }

    public static function tracked(string $environment): Builder
    {
        return self::live($environment)
            ->leftJoin('platform_pending_reviews as r', function ($join): void {
                $join->on('r.kind', '=', 'signals.kind')->on('r.environment', '=', 'signals.environment')->on('r.resource_id', '=', 'signals.resource_id');
            })->select('signals.*', 'r.updated_at as reviewed_at')
            ->selectRaw("COALESCE(r.state,'open') AS state, COALESCE(r.revision,0) AS revision");
    }
}
