<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

final class PlatformOperator
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless($request->user('api')->roles()->whereNull('roles.tenant_id')
            ->where('roles.slug', 'platform_admin')->exists(), 403);
        if(!$request->routeIs('platform.mfa.status','platform.mfa.enroll','platform.mfa.confirm','platform.mfa.unlock','platform.mfa.lock')) {
            $user=$request->user('api');
            if(\App\Services\PlatformMfa::required($user->id) && !\App\Services\PlatformMfa::authorized($request)) {
                return response()->json(['message'=>'Confirme o segundo fator para acessar a administração.','code'=>'platform_mfa_required'],403)->header('Cache-Control','no-store, private');
            }
        }
        if (! $request->routeIs('platform.mfa.status', 'platform.mfa.enroll', 'platform.mfa.confirm', 'platform.mfa.unlock', 'platform.mfa.lock', 'platform.capabilities')) {
            abort_unless(\App\Services\PlatformScopes::allows($request), 403, 'Permissão administrativa insuficiente.');
        }
        return $next($request);
    }
}
