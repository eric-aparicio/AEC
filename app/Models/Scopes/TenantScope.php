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
        // Platform admins can see all tenants (for management only)
        if (Auth::check() && Auth::user()->role === 'platform_admin') {
            return;
        }

        $tenantId = $this->resolveTenantId();

        if ($tenantId) {
            $builder->where($model->getTable() . '.tenant_id', $tenantId);
        }
    }

    protected function resolveTenantId(): ?string
    {
        // Priority 1: Explicitly set tenant context (for API/queue workers)
        if (app()->bound('current.tenant.id')) {
            return app('current.tenant.id');
        }

        // Priority 2: Authenticated user's tenant
        if (Auth::check()) {
            return Auth::user()->tenant_id;
        }

        return null;
    }
}
