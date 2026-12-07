<?php

namespace App\Policies;

use App\Models\ExceptionRequest;
use App\Models\User;

class ExceptionRequestPolicy
{
    public function view(User $user, ExceptionRequest $exception): bool
    {
        // Must be same tenant
        if ($user->tenant_id !== $exception->tenant_id) return false;

        return match ($user->role) {
            'requester'         => $exception->requester_id === $user->id || in_array($user->id, $exception->watchers ?? [], true),
            'manager'           => true,
            'security_reviewer' => true,
            'asset_owner'       => true,
            'auditor'           => true,
            'tenant_admin'      => true,
            'platform_admin'    => true,
            default             => false,
        };
    }

    /**
     * Submit a draft: only its requester (or a tenant admin).
     */
    public function submit(User $user, ExceptionRequest $exception): bool
    {
        if ($user->tenant_id !== $exception->tenant_id) return false;
        if ($exception->state !== ExceptionRequest::STATE_DRAFT) return false;

        return $exception->requester_id === $user->id || $user->isTenantAdmin();
    }

    public function update(User $user, ExceptionRequest $exception): bool
    {
        if ($user->tenant_id !== $exception->tenant_id) return false;
        if ($exception->isTerminal()) return false;
        // Requesters can only edit their own drafts
        if ($user->isRequester()) {
            return $exception->requester_id === $user->id && $exception->state === ExceptionRequest::STATE_DRAFT;
        }
        return $user->hasRole('manager', 'security_reviewer', 'tenant_admin');
    }

    public function revoke(User $user, ExceptionRequest $exception): bool
    {
        if ($user->tenant_id !== $exception->tenant_id) return false;
        if (! $exception->canBeRevoked()) return false;
        return $user->hasRole('security_reviewer', 'tenant_admin', 'platform_admin');
    }

    public function close(User $user, ExceptionRequest $exception): bool
    {
        if ($user->tenant_id !== $exception->tenant_id) return false;
        if ($exception->state !== ExceptionRequest::STATE_PENDING_CLOSURE) return false;
        // Requester closes their own; managers/security can close any
        return $exception->requester_id === $user->id
            || $user->hasRole('manager', 'security_reviewer', 'tenant_admin');
    }

    /**
     * Propose a compensating control: the requester, or security staff.
     */
    public function addControl(User $user, ExceptionRequest $exception): bool
    {
        if ($user->tenant_id !== $exception->tenant_id) return false;
        if ($exception->isTerminal()) return false;

        return $exception->requester_id === $user->id
            || $user->hasRole('security_reviewer', 'tenant_admin');
    }

    /**
     * Verify compensating controls: security reviewers, asset owners and
     * tenant admins, never the requester.
     */
    public function verifyControls(User $user, ExceptionRequest $exception): bool
    {
        if ($user->tenant_id !== $exception->tenant_id) return false;
        if ($exception->requester_id === $user->id) return false;

        return $user->hasRole('security_reviewer', 'asset_owner', 'tenant_admin');
    }

    public function reviewBreakGlass(User $user, ExceptionRequest $exception): bool
    {
        if ($user->tenant_id !== $exception->tenant_id) return false;
        if (! $exception->needsBreakGlassReview()) return false;
        if ($exception->requester_id === $user->id) return false;

        return $user->hasRole('security_reviewer', 'tenant_admin');
    }

    public function requestExtension(User $user, ExceptionRequest $exception): bool
    {
        if ($user->tenant_id !== $exception->tenant_id) return false;
        if (! in_array($exception->state, [ExceptionRequest::STATE_APPROVED, ExceptionRequest::STATE_EXPIRING_SOON], true)) return false;

        return $exception->requester_id === $user->id || $user->isTenantAdmin();
    }

    public function decideExtension(User $user, ExceptionRequest $exception): bool
    {
        if ($user->tenant_id !== $exception->tenant_id) return false;
        if ($exception->state !== ExceptionRequest::STATE_EXTENSION_REQUESTED) return false;
        if ($exception->requester_id === $user->id) return false;

        return $user->hasRole('manager', 'security_reviewer', 'tenant_admin');
    }
}
