<?php

namespace App\Services;

use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Billing authority follows the signed space, not a client-supplied tenant. */
final class WorkspaceBillingAuthority
{
    public static function canManage(User $actor,int $tenant): bool
    {
        if ($tenant!==TenantContext::current() || !$actor->is_active || $actor->privacy_closed_at!==null) return false;
        if (!$actor->roles()->where('roles.tenant_id',$tenant)->where('slug','tenant_admin')->exists()) return false;
        if ((int)$actor->tenant_id===$tenant) return true;
        // Secondary pilot: only the explicit space owner can enter a paid contract.
        return WorkspacePilot::enabled() && DB::table('workspace_profiles')->where('tenant_id',$tenant)
            ->where('owner_user_id',$actor->id)->exists()
            && WorkspacePilot::allowsSession($actor,$tenant,request()->attributes->get('verified_workspace_version'));
    }

    public static function lock(Request $request): User
    {
        abort_unless(DB::transactionLevel()>0,500);
        $tenant=TenantContext::requireId();
        $actor=$request->user('api');
        if ((int)$actor->tenant_id===$tenant) {
            $identity=AccountPrivacy::lockCurrentIdentity($request);
        } else {
            WorkspacePilot::guardSecondaryWrite($actor);
            $identity=User::withoutGlobalScope('tenant')->whereKey($actor->id)->lockForUpdate()->firstOrFail();
        }
        abort_unless(self::canManage($identity,$tenant),403,'Somente administrador autorizado do espaço pode gerir a contratação.');
        return $identity;
    }

    public static function webEnvironments(User $actor,int $tenant): array
    {
        if ((int)$actor->tenant_id!==$tenant) return WorkspacePilot::enabled()?['test']:[];
        return app()->environment(['local','testing'])?['test','production']:['production'];
    }
}
