<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword as CanResetPasswordContract;
use Illuminate\Auth\Passwords\CanResetPassword;
use Illuminate\Notifications\Notifiable;
use PHPOpenSourceSaver\JWTAuth\Contracts\JWTSubject;

class User extends Authenticatable implements JWTSubject, CanResetPasswordContract
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, BelongsToTenant, CanResetPassword;

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new \App\Notifications\ResetPasswordNotification($token));
    }

    protected static function booted(): void
    {
        static::created(function (self $user): void {
            \App\Services\WorkspaceMembershipRegistry::registerPrimary($user);
        });

        static::updating(function (self $user): void {
            if ($user->getRawOriginal('privacy_closed_at') !== null) {
                throw \Illuminate\Validation\ValidationException::withMessages(['account' => 'Perfil encerrado não pode ser reativado ou alterado.']);
            }
        });
    }

    public const USAGE_PROFILES = ['particular', 'repassador', 'lojista'];

    protected $attributes = [
        'is_active' => true,
        'auth_version' => 1,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'company_name',
        'usage_profile',
        'preferences',
        'avatar_path',
        'avatar_external_url',
        'password',
        'tenant_id',
        'email_verified_at',
        'is_active',
        'auth_version',
        'terms_accepted_at',
        'terms_version',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'auth_version',
        'is_active',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'auth_version' => 'integer',
            'preferences' => 'array',
            'terms_accepted_at' => 'datetime',
            'privacy_closed_at' => 'datetime',
        ];
    }

    public function roles(): BelongsToMany
    {
        $tenantId = \App\Support\TenantContext::current() ?? $this->tenant_id;
        if (\App\Services\WorkspacePilot::enabled() && $tenantId !== null && $this->tenant_id !== null && (int) $tenantId !== (int) $this->tenant_id) {
            // Secondary grants are never written to the legacy role_user pivot.
            return $this->belongsToMany(Role::class, 'workspace_membership_roles', 'user_id', 'role_id')
                ->wherePivot('tenant_id', $tenantId)->where('roles.tenant_id', $tenantId)
                ->where(fn($q)=>$q->whereIn('roles.slug',['tenant_admin','tenant_user'])->orWhereRaw('SUBSTR(roles.slug, 1, 17) = ?', [\App\Services\WorkspacePilot::CUSTOM_ROLE_PREFIX]));
        }
        $roles = $this->belongsToMany(Role::class);
        // Relações geradas por whereHas() no CLI não têm tenant_id do modelo:
        // nesse caso quem chama deve escopar a query de users pelo tenant.
        if ($tenantId === null) {
            return $roles;
        }

        return $roles->where(function ($query) use ($tenantId): void {
            $query->where('roles.tenant_id', $tenantId)
                ->orWhere(function ($global): void {
                    $global->whereNull('roles.tenant_id')
                        ->where('roles.slug', 'platform_admin');
                });
        });
    }

    public function socialAccounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class);
    }

    public function hasPermission(string $permission): bool
    {
        return $this->roles()->whereHas('permissions', function ($query) use ($permission): void {
            $query->where('key', $permission);
        })->exists();
    }

    /** @return list<string> */
    public function grantedPermissions(): array
    {
        return $this->roles()->with('permissions')->get()
            ->flatMap(fn (Role $role) => $role->permissions->pluck('key'))
            ->unique()->values()->all();
    }

    public function getJWTIdentifier(): mixed
    {
        return $this->getKey();
    }

    /** @return array<string, mixed> */
    public function getJWTCustomClaims(): array
    {
        return ['av' => (int) $this->auth_version, 'tid' => (int) $this->tenant_id];
    }
}
