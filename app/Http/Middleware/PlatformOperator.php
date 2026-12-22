<?php

namespace App\Http\Middleware;

use App\Services\PlatformMfa;
use App\Services\PlatformScopes;
use Closure;
use Illuminate\Http\Request;

final class PlatformOperator
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user('api');
        abort_unless($user->roles()->whereNull('roles.tenant_id')->where('roles.slug', 'platform_admin')->exists(), 403);
        if ($request->routeIs('platform.mfa.status', 'platform.mfa.enroll', 'platform.mfa.confirm', 'platform.mfa.unlock', 'platform.mfa.lock')) {
            return $next($request);
        }
        $authorized = PlatformMfa::authorized($request);
        if (PlatformMfa::required($user->id) && ! $authorized) {
            return $this->mfaRequired();
        }
        if (! $request->routeIs('platform.capabilities')) {
            abort_unless(PlatformScopes::allows($request), 403, 'Permissão administrativa insuficiente.');
        }
        // Rollout optional only for reads. Administrative mutations always require effective MFA.
        if (! $request->isMethodSafe() && ! $authorized) {
            return $this->mfaRequired();
        }

        return $next($request);
    }

    private function mfaRequired()
    {
        return response()->json(['message' => 'Confirme o segundo fator para acessar a administração.', 'code' => 'platform_mfa_required'], 403)
            ->header('Cache-Control', 'no-store, private');
    }
}
