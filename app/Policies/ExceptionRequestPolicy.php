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
            'requester'         => $exception->requester_id === $user->id || in_array($user->id, $exception->watchers ?? []),
            'manager'           => true,
            'security_reviewer' => true,
            'asset_owner'       => true,
            'auditor'           => true,
            'tenant_admin'      => true,
            'platform_admin'    => true,
            default             => false,
        };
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
        if ($exception->state === ExceptionRequest::STATE_CLOSED) return false;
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
}
