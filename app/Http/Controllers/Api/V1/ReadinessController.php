<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class ReadinessController extends Controller
{
    private const REQUIRED_TABLES = [
        'users', 'roles', 'permissions', 'role_user', 'permission_role', 'auth_security_events', 'migrations',
        'workspace_memberships', 'workspace_profiles', 'workspace_membership_roles', 'workspace_member_invitations',
        'vehicle_catalog_brands', 'vehicle_catalog_models', 'vehicle_catalog_years', 'vehicle_catalog_prices',
        'connection_reports', 'activation_milestones', 'platform_operator_scopes', 'platform_scope_events', 'billing_webhook_daily_metrics',
        'tenants', 'repasse_cases', 'repasse_case_financial_entries', 'repasse_case_financial_documents',
        'repasse_case_evidence', 'repasse_case_tasks', 'repasse_case_checklist', 'repasse_case_checklist_sets',
        'repasse_case_fuel_records', 'vehicle_finance_requests', 'vehicle_cash_movements',
        'vehicle_society_agreements', 'vehicle_society_members', 'vehicle_society_movements',
        'vehicle_society_closeouts', 'vehicle_society_closeout_members', 'vehicle_society_resolution_events',
        'vehicle_access_grants', 'vehicle_collaboration_requests', 'collab_conversations', 'collab_messages', 'collab_notifications',
        'saas_plans', 'saas_subscriptions', 'saas_charges', 'saas_gateways', 'saas_commercial_settings', 'saas_billing_audits',
        'lookup_products', 'lookup_plan_entitlements', 'tenant_lookup_wallets', 'lookup_requests', 'lookup_wallet_ledger', 'lookup_credit_purchases',
        'fcm_devices', 'native_push_devices', 'account_deletion_requests', 'platform_mfa_credentials', 'platform_mfa_grants',
        'marketplace_listings', 'marketplace_listing_media', 'marketplace_listing_events', 'marketplace_listing_reports',
    ];

    public function __invoke(): JsonResponse
    {
        try {
            // Liveness (/health) não consulta dependências. Readiness verifica o banco e a estrutura mínima.
            DB::select('SELECT 1');

            foreach (self::REQUIRED_TABLES as $table) {
                if (! Schema::hasTable($table)) {
                    return $this->response(false);
                }
            }

            // Tables can exist while an additive commercial migration is still pending.
            foreach (['billing_period','channel','contract_cents','store_verified_at','superseded_by_subscription_id','native_reconcile_attempted_at','native_reconcile_outcome'] as $column) {
                if (! Schema::hasColumn('saas_subscriptions', $column)) return $this->response(false);
            }
            foreach (['cycle_started_at','provider_verified_at','reconcile_attempted_at'] as $column) {
                if (! Schema::hasColumn('saas_charges', $column)) return $this->response(false);
            }
            if (! Schema::hasColumn('tenants','store_checkout_snapshot')) return $this->response(false);
            if (! Schema::hasColumn('fcm_devices', 'revoked_at')) return $this->response(false);
            if (! Schema::hasColumn('workspace_member_invitations', 'reactivation_version')) return $this->response(false);
            foreach (['vehicle_access_grants','vehicle_collaboration_requests'] as $table) {
                if (! Schema::hasColumn($table, 'scope_json')) return $this->response(false);
            }
            return $this->response(true);
        } catch (Throwable) {
            // Não retornar exceção, nome do banco, hostname, SQL, variáveis de ambiente ou stack trace.
            return $this->response(false);
        }
    }

    private function response(bool $ready): JsonResponse
    {
        return response()->json([
            'status' => $ready ? 'ready' : 'unavailable',
            'service' => 'fluxo-repasse-api',
            'version' => 'v1',
        ], $ready ? 200 : 503)
            ->header('Cache-Control', 'no-store');
    }
}
