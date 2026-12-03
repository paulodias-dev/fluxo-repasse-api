<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\WorkspaceMembershipRegistry;
use App\Services\WorkspacePilot;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

final class WorkspaceMembershipController extends Controller
{
    public function __construct(private readonly WorkspacePilot $pilot) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user('api');
        $current = TenantContext::requireId();
        if (WorkspacePilot::enabled() && ! WorkspacePilot::isOperator($user) && $user->email_verified_at !== null) {
            return $this->reply(['data' => $this->pilot->contexts($user), 'current_workspace_id' => $current,
                'switching_enabled' => true, 'pilot_only' => true, 'external_invitations_enabled' => true,
                'primary_workspace_available' => WorkspacePilot::allowsSession($user, (int) $user->tenant_id, null),
                'custom_workspace_roles_enabled' => true,
                'cancel_workspace_invitations_enabled' => true,
                'workspace_reactivation_enabled' => true,
                'workspace_parties_enabled' => $user->hasPermission('parties.manage'),
                'can_manage_members' => $this->pilot->canManage($user, $current),
                'can_manage_roles' => $this->pilot->canManage($user, $current) && $user->hasPermission('roles.manage')]);
        }
        $membership = WorkspaceMembershipRegistry::primary($user, $current);
        if (! $membership) {
            return $this->reply(['message' => 'Vínculo do espaço atual indisponível.',
                'code' => 'workspace_registry_unavailable'], 409);
        }
        return $this->reply(['data' => [[
            'id' => (int) $membership->id, 'name' => $membership->name, 'slug' => $membership->slug,
            'membership_id' => (int) $membership->membership_id,
            'roles' => $user->roles()->where('roles.tenant_id', $current)->pluck('slug')->values()->all(), 'current' => true,
        ]], 'current_workspace_id' => $current, 'switching_enabled' => false]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->pilot->assertEnabled($request->user('api'));
        $data = $request->validate([
            'kind' => ['required', Rule::in(['personal', 'company'])],
            'name' => ['required_if:kind,company', 'nullable', 'string', 'min:2', 'max:180'],
            'request_key' => ['required', 'uuid'],
        ]);
        return $this->reply(['data' => ['id' => $this->pilot->create($request->user('api'), $data)]], 200);
    }

    public function switchContext(Request $request): JsonResponse
    {
        $user = $request->user('api');
        $this->pilot->assertEnabled($user);
        $data = $request->validate(['workspace_id' => ['required', 'integer', 'min:1']]);
        $claims = $this->pilot->switchClaims($user, (int) $data['workspace_id']);
        // Never persist a selected workspace in users.tenant_id. Invalidate the
        // incoming token, mint a new context-bound token and reset custom claims.
        $original = JWTAuth::parseToken()->getToken();
        try {
            $token = JWTAuth::claims($claims)->fromUser($user);
            $payload = JWTAuth::setToken($token)->getPayload();
            abort_unless($payload->get('tid') === $claims['tid'] && $payload->get('wsv') === $claims['wsv']
                && $payload->get('av') === $claims['av'], 500, 'Não foi possível emitir a sessão do espaço.');
            JWTAuth::setToken($original)->invalidate();
        } finally {
            JWTAuth::claims([]);
            JWTAuth::unsetToken();
        }
        return $this->reply(['access_token' => $token, 'token_type' => 'Bearer',
            'expires_in' => Auth::guard('api')->factory()->getTTL() * 60,
            'workspace_id' => (int) $claims['tid'], 'pilot_only' => true]);
    }

    public function invitations(Request $request): JsonResponse
    {
        return $this->reply(['data' => $this->pilot->invitations($request->user('api'))]);
    }

    public function invite(Request $request): JsonResponse
    {
        $this->pilot->assertEnabled($request->user('api'));
        $data = $request->validate(['email' => ['required', 'email', 'max:254']]);
        $this->pilot->invite($request->user('api'), $data['email']);
        return $this->reply(['message' => 'Solicitação recebida.'], 202);
    }

    public function cancelInvitation(Request $request): JsonResponse
    {
        $this->pilot->assertEnabled($request->user('api'));
        $data = $request->validate(['email' => ['required', 'email', 'max:254']]);
        $this->pilot->cancelInvitation($request->user('api'), $data['email']);
        return $this->reply(['message' => 'Solicitação de cancelamento registrada.'], 202);
    }

    public function accept(Request $request, int $invitation): JsonResponse
    {
        $this->pilot->accept($request->user('api'), $invitation);
        return $this->reply(['message' => 'Convite aceito.']);
    }

    public function decline(Request $request, int $invitation): JsonResponse
    {
        $this->pilot->decline($request->user('api'), $invitation);
        return $this->reply(['message' => 'Convite recusado.']);
    }

    public function role(Request $request, int $member): JsonResponse
    {
        $data = $request->validate(['role' => ['required', 'string', 'regex:/^(tenant_admin|tenant_user|workspace_custom_[a-f0-9]{32})$/']]);
        $this->pilot->changeRole($request->user('api'), $member, $data['role']);
        return $this->reply(['message' => 'Papel atualizado.']);
    }

    public function roles(Request $request): JsonResponse
    {
        return $this->reply($this->pilot->roleCatalog($request->user('api')));
    }

    public function createRole(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:100'],
            'permissions' => ['present', 'array', 'max:7'],
            'permissions.*' => ['required', 'string', 'distinct', Rule::in(WorkspacePilot::CUSTOM_PERMISSION_KEYS)]]);
        return $this->reply(['data' => $this->pilot->createCustomRole($request->user('api'), $data['name'], $data['permissions'])], 201);
    }

    public function members(Request $request): JsonResponse
    {
        return $this->reply(['data' => $this->pilot->members($request->user('api'))]);
    }

    public function revoke(Request $request, int $member): JsonResponse
    {
        $this->pilot->revoke($request->user('api'), $member);
        return $this->reply(['message' => 'Vínculo revogado.']);
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'no-store, private');
    }
}
