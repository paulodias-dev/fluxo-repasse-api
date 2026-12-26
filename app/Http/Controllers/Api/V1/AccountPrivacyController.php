<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AccountPrivacy;
use App\Services\AuthEventRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AccountPrivacyController extends Controller
{
    public function export(Request $request, AuthEventRecorder $events): JsonResponse
    {
        $request->validate(['user_id' => 'prohibited', 'tenant_id' => 'prohibited']);
        $data = DB::transaction(function () use ($request, $events): array {
            $user = AccountPrivacy::lockCurrentIdentity($request);
            $memberships = DB::table('workspace_memberships')->where('user_id', $user->id)
                ->orderBy('id')->get(['tenant_id', 'state', 'origin', 'joined_at', 'revoked_at']);
            $providers = DB::table('social_accounts')->where('user_id', $user->id)
                ->distinct()->orderBy('provider')->pluck('provider');
            $deletion = DB::table('account_deletion_requests')->where('user_id', $user->id)
                ->where('tenant_id', $user->tenant_id)->first(['status', 'requested_at', 'cancelled_at', 'profile_closed_at']);
            $events->record('account_privacy_exported', $request, $user);

            return [
                'schema' => 'fluxo-repasse-personal-profile-v1',
                'generated_at' => now()->toIso8601String(),
                'scope' => 'Dados cadastrais próprios, preferências, termos, provedores vinculados, vínculos e solicitação de encerramento. Não inclui documentos, conversas, dados de terceiros ou dossiês de empresas.',
                'profile' => $user->only(['id', 'name', 'email', 'phone', 'company_name', 'usage_profile',
                    'email_verified_at', 'terms_accepted_at', 'terms_version', 'created_at']),
                'preferences' => array_intersect_key($user->preferences ?? [], array_flip(['theme_mode', 'sidebar_collapsed', 'vehicle_view', 'marketplace_view'])),
                'linked_providers' => $providers,
                'workspace_memberships' => $memberships,
                'deletion_request' => $deletion,
            ];
        }, 3);

        return response()->json($data)->header('Cache-Control', 'no-store, private')
            ->header('Content-Disposition', 'attachment; filename="fluxo-repasse-meus-dados.json"');
    }

    public function revokeSessions(Request $request, AuthEventRecorder $events): JsonResponse
    {
        $request->validate(['confirm' => 'required|accepted', 'user_id' => 'prohibited', 'tenant_id' => 'prohibited']);
        DB::transaction(function () use ($request, $events): void {
            $user = AccountPrivacy::lockCurrentIdentity($request);
            $user->auth_version = (int) $user->auth_version + 1;
            $user->save();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            DB::table('native_push_devices')->where('user_id', $user->id)->delete();
            DB::table('fcm_devices')->where('user_id', $user->id)->delete();
            DB::table('platform_mfa_grants')->where('user_id', $user->id)->delete();
            $events->record('all_sessions_revoked', $request, $user);
        }, 3);

        // auth_version invalidates all older JWTs, including refresh and this token.
        return response()->json(['message' => 'Todas as sessões foram revogadas. Entre novamente.'])
            ->header('Cache-Control', 'no-store, private');
    }
}
