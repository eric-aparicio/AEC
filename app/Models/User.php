<?php

namespace App\Models;

use App\Models\Concerns\HasTenancy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\SoftDeletes;

class User extends Authenticatable implements \Illuminate\Contracts\Translation\HasLocalePreference
{
    use HasFactory, Notifiable, HasUuids, SoftDeletes, HasTenancy;

    // Role constants
    const ROLE_REQUESTER          = 'requester';
    const ROLE_MANAGER            = 'manager';
    const ROLE_SECURITY_REVIEWER  = 'security_reviewer';
    const ROLE_ASSET_OWNER        = 'asset_owner';
    const ROLE_AUDITOR            = 'auditor';
    const ROLE_TENANT_ADMIN       = 'tenant_admin';
    const ROLE_PLATFORM_ADMIN     = 'platform_admin';

    protected $fillable = [
        'tenant_id', 'name', 'email', 'password', 'role',
        'department', 'manager_id', 'external_id', 'avatar_url', 'is_active', 'locale',
    ];

    protected $hidden = [
        'password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'last_login_at'     => 'datetime',
        'password'          => 'hashed',
        'is_active'         => 'boolean',
        'two_factor_secret'         => 'encrypted',
        'two_factor_recovery_codes' => 'encrypted:array',
        'two_factor_confirmed_at'   => 'datetime',
    ];

    /** Language for e-mails: the user's choice, else the organization's */
    public function preferredLocale(): string
    {
        return $this->locale ?: ($this->tenant?->locale ?: config('app.locale'));
    }

    public function hasTwoFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null && $this->two_factor_secret !== null;
    }

    /** @return string[] plain recovery codes (stored encrypted) */
    public static function newRecoveryCodes(): array
    {
        return collect(range(1, 8))
            ->map(fn () => \Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(5) . '-' . \Illuminate\Support\Str::random(5)))
            ->all();
    }

    // -----------------------------------------------------------------------
    // Relationships
    // -----------------------------------------------------------------------

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function manager()
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function submittedExceptions()
    {
        return $this->hasMany(ExceptionRequest::class, 'requester_id');
    }

    public function approvalSteps()
    {
        return $this->hasMany(ApprovalStep::class, 'approver_id');
    }

    // -----------------------------------------------------------------------
    // Role helpers
    // -----------------------------------------------------------------------

    public function hasRole(string ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }

    public function isRequester(): bool   { return $this->role === self::ROLE_REQUESTER; }
    public function isManager(): bool     { return $this->role === self::ROLE_MANAGER; }
    public function isSecurityReviewer(): bool { return $this->role === self::ROLE_SECURITY_REVIEWER; }
    public function isAssetOwner(): bool  { return $this->role === self::ROLE_ASSET_OWNER; }
    public function isAuditor(): bool     { return $this->role === self::ROLE_AUDITOR; }
    public function isTenantAdmin(): bool { return $this->role === self::ROLE_TENANT_ADMIN; }
    public function isPlatformAdmin(): bool { return $this->role === self::ROLE_PLATFORM_ADMIN; }

    /**
     * Users who can approve requests (managers and above)
     */
    public function canApprove(): bool
    {
        return $this->hasRole(
            self::ROLE_MANAGER,
            self::ROLE_SECURITY_REVIEWER,
            self::ROLE_ASSET_OWNER,
            self::ROLE_TENANT_ADMIN
        );
    }
}
