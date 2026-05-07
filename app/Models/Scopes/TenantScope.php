<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * Global Scope that automatically filters all queries by the current tenant.
 * This is the primary defense against cross-tenant IDOR vulnerabilities.
 *
 * CRITICAL: This scope is bypassed when:
 * - withoutGlobalScope(TenantScope::class) is called explicitly (only in seeds/admin)
 * - The authenticated user has role 'platform_admin'
 *
 * Any new model that stores tenant data MUST use this scope via the HasTenancy trait.
 */
class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        // 1. Check if user is already resolved in the auth guard.
        // We use hasUser() instead of check() to avoid triggering recursive DB queries.
        if (Auth::hasUser()) {
            $user = Auth::user();
            
            // Platform admins can see all tenants
            if ($user->role === 'platform_admin') {
                return;
            }

            $builder->where($model->getTable() . '.tenant_id', $user->tenant_id);
            return;
        }

        // 2. Explicitly bound tenant context (e.g., for API, queue workers, or seeders)
        if (app()->bound('current.tenant.id')) {
            $builder->where($model->getTable() . '.tenant_id', app('current.tenant.id'));
            return;
        }

        // 3. If no user is logged in (e.g., during login process itself), we do NOT apply the scope.
        // This allows the initial login query (find by email) to succeed.
    }
}
