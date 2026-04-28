<?php

namespace App\Models\Concerns;

use App\Models\Scopes\TenantScope;
use Illuminate\Support\Facades\Auth;

/**
 * Trait to add automatic tenant isolation to any Eloquent model.
 * Apply this trait + booted() hook to all tenant-scoped models.
 */
trait HasTenancy
{
    public static function bootHasTenancy(): void
    {
        // Register the global scope on every query
        static::addGlobalScope(new TenantScope());

        // Automatically inject tenant_id on creation
        static::creating(function ($model) {
            if (empty($model->tenant_id)) {
                $model->tenant_id = static::resolveTenantIdForCreation();
            }
        });
    }

    protected static function resolveTenantIdForCreation(): ?string
    {
        if (app()->bound('current.tenant.id')) {
            return app('current.tenant.id');
        }

        if (Auth::check()) {
            return Auth::user()->tenant_id;
        }

        return null;
    }

    /**
     * Helper to bypass tenant scope for cross-tenant admin operations.
     * Use ONLY in platform admin controllers and seeders.
     */
    public static function allTenants(): \Illuminate\Database\Eloquent\Builder
    {
        return static::withoutGlobalScope(TenantScope::class);
    }
}
