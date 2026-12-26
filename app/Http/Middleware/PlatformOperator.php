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
        $mfaRequired = PlatformMfa::required($user->id);
        // Publicar um anúncio já submetido é uma decisão comercial simples.
        // O administrador continua sujeito ao JWT, ao papel global e ao
        // escopo moderation.write, mas essa decisão não deve abrir senha/MFA.
        $approvalWithoutMfa = $request->routeIs('platform.marketplace.review')
            && $request->input('decision') === 'approve';
        if ($mfaRequired && ! $authorized && ! $approvalWithoutMfa) {
            return $this->mfaRequired();
        }
        if (! $request->routeIs('platform.capabilities')) {
            abort_unless(PlatformScopes::allows($request), 403, 'Permissão administrativa insuficiente.');
        }
        // When the rollout is optional, the authenticated platform administrator can
        // use the console normally. Enrolled/restricted operators still pass through
        // the MFA check above before both reads and mutations are executed.

        return $next($request);
    }

    private function mfaRequired()
    {
        return response()->json(['message' => 'Confirme o segundo fator para acessar a administração.', 'code' => 'platform_mfa_required'], 403)
            ->header('Cache-Control', 'no-store, private');
    }
}
