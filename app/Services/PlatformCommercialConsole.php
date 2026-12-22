<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PlatformCommercialConsole
{
    /** One contract per tenant, with identical tie-breaking on MySQL and SQLite. */
    public static function eligible(string $environment): Builder
    {
        $filter = static function (Builder $q, string $alias) use ($environment): void {
            $q->where($alias.'.environment', $environment)
                ->where($alias.'.paid_until', '>', now())
                ->whereNotIn($alias.'.status', ['superseded', 'conflict'])
                ->whereNull($alias.'.superseded_by_subscription_id');
        };
        $q = DB::table('saas_subscriptions as s');
        $filter($q, 's');
        $q->whereNotExists(function (Builder $later) use ($filter): void {
            $later->selectRaw('1')->from('saas_subscriptions as later')->whereColumn('later.tenant_id', 's.tenant_id');
            $filter($later, 'later');
            $later->where(fn (Builder $order) => $order->whereColumn('later.created_at', '>', 's.created_at')
                ->orWhere(fn (Builder $tie) => $tie->whereColumn('later.created_at', 's.created_at')->whereColumn('later.id', '>', 's.id')));
        });

        return $q;
    }

    public static function recurring(string $environment): Builder
    {
        // A nonrenewing effective contract must not be replaced by an older renewable one.
        return self::eligible($environment)->join('tenants as t', 't.id', '=', 's.tenant_id')
            ->where('t.is_active', true)->whereIn('s.status', ['active', 'authorized'])->whereNull('s.cancelled_at');
    }

    public static function accounts(): Builder
    {
        // Quotas and conversion are always production entitlement, independent of sandbox filters.
        $paid = self::eligible('production')->select('s.*');
        $last = DB::table('users')->where('is_active', true)->whereNull('privacy_closed_at')
            ->selectRaw('tenant_id, MAX(last_activity) AS last_activity')->groupBy('tenant_id');
        $vehicles = DB::table('repasse_cases')->whereNull('admin_deleted_at')->where('status', 'draft')->whereNull('sold_on')
            ->selectRaw('tenant_id, COUNT(*) AS used')->groupBy('tenant_id');
        $photoCounts = DB::table('repasse_case_evidence as e')->join('repasse_cases as v', function ($join): void {
            $join->on('v.id', '=', 'e.repasse_case_id')->on('v.tenant_id', '=', 'e.tenant_id');
        })->whereNull('v.admin_deleted_at')->whereNull('e.archived_at')->where('e.document_type', 'foto_veiculo')
            ->where('e.mime', 'like', 'image/%')->selectRaw('e.tenant_id, e.repasse_case_id, COUNT(*) AS used')->groupBy('e.tenant_id', 'e.repasse_case_id');
        $photos = DB::query()->fromSub($photoCounts, 'photo_counts')->selectRaw('tenant_id, MAX(used) AS used')->groupBy('tenant_id');
        $base = DB::table('tenants as t')->leftJoinSub($paid, 's', 's.tenant_id', '=', 't.id')
            ->leftJoin('saas_plans as paid_plan', 'paid_plan.id', '=', 's.plan_id')
            ->leftJoin('saas_plans as base_plan', 'base_plan.id', '=', 't.saas_plan_id')
            ->leftJoinSub(DB::table('saas_plans')->where('default_free', true)->orderBy('id')->limit(1), 'free_plan', function ($join): void {
                $join->where('t.saas_managed', true)->whereNull('t.saas_plan_id');
            })->leftJoinSub($last, 'activity', 'activity.tenant_id', '=', 't.id')
            ->leftJoinSub($vehicles, 'vehicles', 'vehicles.tenant_id', '=', 't.id')
            ->leftJoinSub($photos, 'photos', 'photos.tenant_id', '=', 't.id')
            ->select('t.id', 't.name', 't.is_active', 't.saas_managed', 't.created_at', 'activity.last_activity', 's.id as subscription_id', 's.paid_until')
            ->selectRaw('CASE WHEN s.id IS NOT NULL THEN COALESCE(s.plan_name_snapshot, paid_plan.name) ELSE COALESCE(base_plan.name, free_plan.name) END AS plan_name')
            ->selectRaw('CASE WHEN s.snapshot_at IS NOT NULL THEN s.vehicle_limit_snapshot WHEN s.id IS NOT NULL THEN paid_plan.vehicle_limit WHEN base_plan.id IS NOT NULL THEN base_plan.vehicle_limit ELSE free_plan.vehicle_limit END AS vehicle_limit')
            ->selectRaw('CASE WHEN s.snapshot_at IS NOT NULL THEN s.photo_limit_snapshot WHEN s.id IS NOT NULL THEN paid_plan.photo_limit WHEN base_plan.id IS NOT NULL THEN base_plan.photo_limit ELSE free_plan.photo_limit END AS photo_limit')
            ->selectRaw('COALESCE(vehicles.used,0) AS vehicles_used, COALESCE(photos.used,0) AS max_photos_used');

        return DB::query()->fromSub($base, 'accounts');
    }

    public static function segment(Builder $q, string $segment): Builder
    {
        return match ($segment) {
            'idle' => $q->where('is_active', true)->where('created_at', '<=', now()->subDays(15))
                ->where(fn (Builder $w) => $w->whereNull('last_activity')->orWhere('last_activity', '<=', now()->subDays(15))),
            'conversion' => $q->where('is_active', true)->where('saas_managed', true)->whereNull('subscription_id')->where('last_activity', '>=', now()->subDays(30)),
            'quota' => $q->where('is_active', true)->where(fn (Builder $w) => $w->where(fn (Builder $v) => $v->whereNotNull('vehicle_limit')->whereColumn('vehicles_used', '>=', 'vehicle_limit'))
                ->orWhere(fn (Builder $p) => $p->whereNotNull('photo_limit')->whereColumn('max_photos_used', '>=', 'photo_limit'))),
            'paid' => $q->whereNotNull('subscription_id'),
            'unpaid' => $q->whereNull('subscription_id'),
            default => $q,
        };
    }

    public static function charges(string $environment): Builder
    {
        return DB::table('saas_charges as c')->join('tenants as t', 't.id', '=', 'c.tenant_id')
            ->join('saas_subscriptions as s', fn ($join) => $join->on('s.id', '=', 'c.subscription_id')->on('s.tenant_id', '=', 'c.tenant_id')->on('s.environment', '=', 'c.environment'))
            ->where('c.environment', $environment);
    }

    public static function window(Builder $q, array $v, string $column): Builder
    {
        if (isset($v['from'], $v['to'])) {
            $q->whereBetween($column, [$v['from'].' 00:00:00', $v['to'].' 23:59:59.999999']);
        }

        return $q;
    }
}
