<?php

namespace App\Services;

use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AccountPrivacy
{
    /** The signed primary context is mandatory; never accept another subject. */
    public static function lockCurrentIdentity(Request $request): User
    {
        abort_unless(DB::transactionLevel() > 0, 500);
        $actor = $request->user('api');
        $user = User::withoutGlobalScope('tenant')->whereKey($actor->id)->lockForUpdate()->firstOrFail();
        $version = $request->attributes->get('verified_auth_version');
        $tenant = TenantContext::requireId();
        abort_unless((int) $user->tenant_id === $tenant && is_int($version)
            && $version === (int) $user->auth_version
            && WorkspacePilot::allowsSession($user, $tenant, null), 401, 'Sessão inválida.');

        return $user;
    }
}
