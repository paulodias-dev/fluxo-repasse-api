<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\SocialOnboardingRequiredException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ChangePasswordRequest;
use App\Http\Requests\Api\V1\LoginRequest;
use App\Http\Requests\Api\V1\SocialLoginRequest;
use App\Http\Requests\Api\V1\UpdateProfileRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AuthEventRecorder;
use App\Services\MediaStorage;
use App\Services\SocialAuthService;
use App\Support\OperationalAccessCatalog;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PHPOpenSourceSaver\JWTAuth\Exceptions\JWTException;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

final class AuthController extends Controller
{
    public function __construct(
        private readonly AuthEventRecorder $events,
        private readonly SocialAuthService $socialAuth,
        private readonly MediaStorage $media,
    ) {}

    public function login(LoginRequest $request): JsonResponse
    {
        $credentials = $request->validated();
        $user = User::query()->where('email', $credentials['email'])->first();

        if (! $user || ! Hash::check($credentials['password'], (string) $user->getRawOriginal('password'))) {
            $this->events->record('login_failed', $request);

            return response()->json(['message' => 'Credenciais inválidas.'], 401)
                ->header('Cache-Control', 'no-store');
        }

        if (config('auth.require_email_verification') && $user->email_verified_at === null) {
            $this->events->record('login_blocked_unverified', $request, $user);

            return response()->json([
                'message' => 'Confirme seu e-mail antes de entrar. Se necessário, solicite um novo link de confirmação.',
            ], 403)->header('Cache-Control', 'no-store');
        }

        if (! $user->is_active) {
            $this->events->record('login_failed', $request, $user);

            return response()->json(['message' => 'Credenciais inválidas.'], 401)
                ->header('Cache-Control', 'no-store');
        }

        $token = $this->loginWorkspaceToken($user);
        if ($token === null) {
            return response()->json(['message' => 'Empresa não autorizada.'], 403)
                ->header('Cache-Control', 'no-store');
        }

        DB::table('users')->where('id', $user->id)->update([
            'first_observed_login' => DB::raw('COALESCE(first_observed_login, CURRENT_TIMESTAMP)'),
            'last_observed_login' => now(), 'last_activity' => now(), 'last_login_method' => 'password',
        ]);
        $this->events->record('login_succeeded', $request, $user);

        return $this->tokenResponse($token);
    }

    public function appleChallenge(\App\Services\AppleIdentity $identity): JsonResponse
    {
        return response()->json(['data' => ['nonce' => $identity->challenge()]])
            ->header('Cache-Control', 'no-store, private');
    }

    public function appleLogin(\App\Http\Requests\Api\V1\AppleLoginRequest $request, \App\Services\AppleAccountService $apple): JsonResponse
    {
        try {
            $user = $apple->authenticate($request->validated(), $request);
        } catch (SocialOnboardingRequiredException) {
            return response()->json([
                'code' => 'social_onboarding_required',
                'message' => 'Este é seu primeiro acesso. Aceite os termos para criar seu ambiente.',
            ], 409)->header('Cache-Control', 'no-store');
        }
        $token = $this->loginWorkspaceToken($user);
        if ($token === null) {
            return response()->json(['message' => 'Empresa não autorizada.'], 403)->header('Cache-Control', 'no-store');
        }
        DB::table('users')->where('id', $user->id)->update([
            'first_observed_login' => DB::raw('COALESCE(first_observed_login, CURRENT_TIMESTAMP)'),
            'last_observed_login' => now(), 'last_activity' => now(), 'last_login_method' => 'apple',
        ]);

        return $this->tokenResponse($token);
    }

    public function socialLogin(SocialLoginRequest $request): JsonResponse
    {
        try {
            $user = $this->socialAuth->authenticate($request->validated(), $request);
        } catch (SocialOnboardingRequiredException) {
            return response()->json([
                'code' => 'social_onboarding_required',
                'message' => 'Este é seu primeiro acesso. Aceite os termos para criar seu ambiente e continuar.',
            ], 409)->header('Cache-Control', 'no-store');
        }

        $token = $this->loginWorkspaceToken($user);
        if ($token === null) {
            return response()->json(['message' => 'Empresa não autorizada.'], 403)->header('Cache-Control', 'no-store');
        }
        DB::table('users')->where('id', $user->id)->update([
            'first_observed_login' => DB::raw('COALESCE(first_observed_login, CURRENT_TIMESTAMP)'),
            'last_observed_login' => now(), 'last_activity' => now(), 'last_login_method' => $request->validated('provider'),
        ]);

        return $this->tokenResponse($token);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);
        Password::sendResetLink(['email' => mb_strtolower(trim($data['email']))]);

        // Não revela se a conta existe. Isso evita enumeração de usuários.
        return response()->json([
            'message' => 'Se o e-mail estiver cadastrado, enviaremos um link para redefinir a senha.',
        ])->header('Cache-Control', 'no-store');
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
        ]);
        $resetUser = null;
        $status = Password::reset($data, function (User $user, string $password) use (&$resetUser): void {
            $resetUser = $user;
            $user->password = $password;
            $user->auth_version = (int) $user->auth_version + 1;
            $user->save();
        });
        if ($status !== Password::PASSWORD_RESET) {
            return response()->json(['message' => 'O link é inválido ou expirou. Solicite uma nova redefinição.'], 422)
                ->header('Cache-Control', 'no-store');
        }
        if ($resetUser instanceof User) {
            $this->events->record('password_reset', $request, $resetUser);
        }

        return response()->json(['message' => 'Senha redefinida. Entre novamente com a nova senha.'])
            ->header('Cache-Control', 'no-store');
    }

    public function me(): JsonResponse
    {
        $user = Auth::guard('api')->user();

        return response()->json([
            'data' => [
                'id' => $user->getAuthIdentifier(),
                ...$this->profileData($user),
                'permissions' => $user->grantedPermissions(),
                'roles' => $user->roles()->pluck('slug')->values()->all(),
                'workspace_pilot_available' => \App\Services\WorkspacePilot::enabled() && ! \App\Services\WorkspacePilot::isOperator($user) && $user->email_verified_at !== null,
                'workspace_secondary' => (int) $user->tenant_id !== \App\Support\TenantContext::requireId(),
                'workspace_mode' => (int) $user->tenant_id === \App\Support\TenantContext::requireId() ? 'primary' : 'secondary',
                'workspace_switching_enabled' => \App\Services\WorkspacePilot::enabled() && ! \App\Services\WorkspacePilot::isOperator($user) && $user->email_verified_at !== null,
                'tenant_id' => \App\Support\TenantContext::requireId(),
                'tenant' => Tenant::query()->whereKey(\App\Support\TenantContext::requireId())->first(['id', 'name', 'slug']),
                'access_diagnostic' => $this->diagnostic($user),
            ],
        ])->header('Cache-Control', 'no-store');
    }

    /** Usage profile is descriptive only; never changes tenant, roles, quotas or grants. */
    public function updateUsageProfile(\App\Http\Requests\Api\V1\UpdateUsageProfileRequest $request): JsonResponse
    {
        $profile = $request->validated('usage_profile');
        $saved = DB::transaction(function () use ($request, $profile): string {
            $user = User::query()->whereKey($request->user('api')->getKey())->lockForUpdate()->firstOrFail();
            $version = JWTAuth::parseToken()->getPayload()->get('av');
            if (! $user->is_active || $user->privacy_closed_at !== null || ! is_int($version) || $version !== (int) $user->auth_version) {
                throw new AuthenticationException('Sessão inválida.');
            }
            if ($user->usage_profile !== $profile) {
                $user->usage_profile = $profile;
                $user->save();
                $this->events->record('usage_profile_updated', $request, $user);
            }

            return $profile;
        });

        return response()->json(['data' => ['usage_profile' => $saved]])->header('Cache-Control', 'no-store, private');
    }

    /** Per-user UI preferences; the user ID comes exclusively from the JWT session. */
    public function updatePreferences(Request $request): JsonResponse
    {
        $changes = $request->validate([
            'theme_mode' => ['sometimes', 'required', Rule::in(['light', 'dark', 'system'])],
            'sidebar_collapsed' => ['sometimes', 'required', 'boolean'],
            'vehicle_view' => ['sometimes', 'required', Rule::in(['list', 'grid'])],
            'marketplace_view' => ['sometimes', 'required', Rule::in(['list', 'grid'])],
        ]);

        $preferences = DB::transaction(function () use ($request, $changes): array {
            $user = User::query()->whereKey($request->user('api')->getKey())->lockForUpdate()->firstOrFail();
            $preferences = array_replace($this->defaultPreferences(), $user->preferences ?? [], $changes);
            $user->preferences = $preferences;
            $user->save();

            return $preferences;
        });

        return response()->json(['data' => $preferences])->header('Cache-Control', 'no-store, private');
    }

    public function updateProfile(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user('api');
        $data = $request->validated();
        $oldAvatarPath = $user->avatar_path;
        $newAvatarPath = null;

        if ($request->hasFile('avatar')) {
            $newAvatarPath = $this->media->store($request->file('avatar'), 'avatars/'.$user->getKey());
        }

        try {
            [$fresh, $emailChanged] = DB::transaction(function () use ($user, $data, $newAvatarPath): array {
                $current = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
                $emailChanged = $current->email !== $data['email'];

                unset($data['avatar']);
                if ($newAvatarPath !== null) {
                    $data['avatar_path'] = $newAvatarPath;
                }

                $current->fill($data);
                if ($emailChanged) {
                    $current->auth_version = (int) $current->auth_version + 1;
                }
                $current->save();

                return [$current, $emailChanged];
            });
        } catch (\Throwable $exception) {
            if ($newAvatarPath !== null) {
                $this->media->delete($newAvatarPath);
            }

            throw $exception;
        }

        if ($oldAvatarPath !== null && $newAvatarPath !== null && str_starts_with($oldAvatarPath, 'avatars/')) {
            $this->media->delete($oldAvatarPath);
        }

        $response = [
            'data' => [
                'id' => $fresh->getKey(),
                ...$this->profileData($fresh),
                'permissions' => $fresh->grantedPermissions(),
                'roles' => $fresh->roles()->pluck('slug')->values()->all(),
                'tenant_id' => (int) $fresh->tenant_id,
                'tenant' => Tenant::query()->whereKey($fresh->tenant_id)->first(['id', 'name', 'slug']),
            ],
        ];

        if ($emailChanged) {
            $token = Auth::guard('api')->login($fresh);
            $response['access_token'] = $token;
            $response['expires_in'] = Auth::guard('api')->factory()->getTTL() * 60;
        }

        $this->events->record($emailChanged ? 'account_email_changed' : 'account_updated', $request, $fresh);

        return response()->json($response)->header('Cache-Control', 'no-store');
    }

    public function access(): JsonResponse
    {
        $user = Auth::guard('api')->user();

        return response()->json([
            'data' => $this->diagnostic($user),
        ])->header('Cache-Control', 'no-store, private');
    }

    private function diagnostic(User $user): array
    {
        $granted = $user->grantedPermissions();
        $platformAdmin = $user->roles()->where('slug', 'platform_admin')->exists();
        $missing = $platformAdmin
            ? OperationalAccessCatalog::missingForAdmin($granted) : [];

        return [
            'is_platform_admin' => $platformAdmin,
            'granted_count' => count($granted),
            'expected_admin_count' => count(OperationalAccessCatalog::keys()),
            'missing_admin_permissions' => $missing,
            'admin_role_incomplete' => $platformAdmin && $missing !== [],
            'modules' => OperationalAccessCatalog::modulesFor($granted),
            'financial_operations_enabled' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function defaultPreferences(): array
    {
        return [
            'theme_mode' => 'system',
            'sidebar_collapsed' => false,
            'vehicle_view' => 'list',
            'marketplace_view' => 'list',
        ];
    }

    private function profileData(User $user): array
    {
        return [
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'company_name' => $user->company_name,
            'usage_profile' => $user->usage_profile,
            'preferences' => array_replace($this->defaultPreferences(), $user->preferences ?? []),
            'avatar_url' => $user->avatar_external_url
                ?? ($user->avatar_path !== null ? $this->avatarUrl($user->avatar_path) : null),
            'email_verified_at' => $user->email_verified_at?->toISOString(),
        ];
    }

    private function avatarUrl(string $path): string
    {
        // A URL generated only from APP_URL can point to the wrong host after
        // a cPanel deployment. The request origin is the API origin actually
        // serving the public storage link (or its Laravel fallback route).
        return rtrim(request()->getSchemeAndHttpHost(), '/').'/avatar/'.ltrim($path, '/');
    }

    public function refresh(): JsonResponse
    {
        try {
            // O refresh é permitido durante a janela de renovação mesmo depois
            // do vencimento do access token. O JWTAuth valida a assinatura,
            // a blacklist, a janela de refresh e preserva auth_version.
            $token = JWTAuth::parseToken()->refresh();
            $payload = JWTAuth::setToken($token)->getPayload();
            $user = User::query()->find($payload->get('sub'));
            $version = $payload->get('av');
            $tenantId = $payload->get('tid');

            if (! $user || $user->privacy_closed_at !== null || ! $user->is_active || ! is_int($version) || $version !== (int) $user->auth_version ||
                ! is_int($tenantId) || ! \App\Services\WorkspacePilot::allowsSession($user, $tenantId, $payload->get('wsv'))) {
                JWTAuth::setToken($token)->invalidate();

                return response()->json(['message' => 'Sessão inválida ou conta desativada.'], 401)
                    ->header('Cache-Control', 'no-store');
            }
        } catch (JWTException) {
            return response()->json(['message' => 'Token inválido ou expirado.'], 401)
                ->header('Cache-Control', 'no-store');
        }

        $this->events->record('token_refreshed', request(), $user);

        return $this->tokenResponse($token);
    }

    public function logout(): JsonResponse
    {
        $user = Auth::guard('api')->user();
        Auth::guard('api')->logout();
        $this->events->record('logout', request(), $user);

        return response()->json(['message' => 'Sessão encerrada.'])
            ->header('Cache-Control', 'no-store');
    }

    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $user = Auth::guard('api')->user();
        $data = $request->validated();

        // A atualização da senha, versão de sessão e auditoria são atômicas.
        DB::transaction(function () use ($user, $data, $request): void {
            $current = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $tokenVersion = JWTAuth::parseToken()->getPayload()->get('av');

            if (! $current->is_active || ! is_int($tokenVersion) ||
                $tokenVersion !== (int) $current->auth_version) {
                throw new AuthenticationException('Sessão inválida.');
            }

            if (! Hash::check($data['current_password'], $current->password)) {
                throw ValidationException::withMessages([
                    'current_password' => ['Senha atual incorreta.'],
                ]);
            }

            $current->password = $data['new_password'];
            $current->auth_version = (int) $current->auth_version + 1;
            $current->save();
            $this->events->record('password_changed', $request, $current);
        });

        // A nova auth_version invalida todos os JWTs antigos, mesmo que a blacklist falhe.
        Auth::guard('api')->logout();

        return response()->json([
            'message' => 'Senha alterada. Entre novamente com a nova senha.',
        ])->header('Cache-Control', 'no-store');
    }

    private function loginWorkspaceToken(User $user): ?string
    {
        return DB::transaction(function () use ($user): ?string {
            $identity = User::withoutGlobalScope('tenant')->whereKey($user->id)->lockForUpdate()->first();
            if (! $identity || (int) $identity->auth_version !== (int) $user->auth_version) return null;
            $claims = \App\Services\WorkspacePilot::loginClaims($identity);
            if ($claims === null) return null;

            if ($claims['tid'] === (int) $identity->tenant_id) {
                app(\App\Services\WorkspacePilot::class)->ensurePersonalForNewOwner($identity);
                return Auth::guard('api')->login($identity);
            }
            $link = DB::table('workspace_memberships')->where('user_id', $identity->id)
                ->where('tenant_id', $claims['tid'])->lockForUpdate()->first();
            if (! $link || ! \App\Services\WorkspacePilot::allowsSession($identity, $claims['tid'], $claims['wsv'])) return null;
            try {
                $token = JWTAuth::claims($claims)->fromUser($identity);
                $payload = JWTAuth::setToken($token)->getPayload();
                abort_unless($payload->get('tid') === $claims['tid']
                    && $payload->get('wsv') === $claims['wsv'] && $payload->get('av') === $claims['av'], 500);
                return $token;
            } finally {
                JWTAuth::claims([]);
                JWTAuth::unsetToken();
            }
        }, 3);
    }

    private function tokenResponse(string $token): JsonResponse
    {
        return response()->json([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'expires_in' => Auth::guard('api')->factory()->getTTL() * 60,
        ])->header('Cache-Control', 'no-store');
    }
}
