<?php

namespace App\Services;

use App\Exceptions\WorkflowException;
use App\Models\ApprovalRule;
use App\Models\ApprovalStep;
use App\Models\ExceptionRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Approval Engine - Evaluates approval rules and generates ApprovalStep records.
 *
 * Rules are evaluated by priority (ascending). The first matching rule wins.
 * If no rule matches, a fallback rule is applied (Manager + Security).
 *
 * Steps are sequential: only the lowest pending step of an exception that is
 * awaiting approval can be decided. A rejection ends the flow and skips the
 * remaining steps. The requester can never approve their own request.
 */
class ApprovalEngine
{
    /**
     * Evaluate rules for a given exception and generate the approval steps.
     *
     * When the exception already has steps (re-evaluation after a manual risk
     * override) the pending ones are marked as superseded and the new steps
     * are appended after them, so the decision history is never deleted.
     *
     * A quorum step (quorum_required_count = N) becomes N parallel rows with
     * the same step_order, each assigned to a different person: all of them
     * must approve before the flow moves on.
     *
     * @throws WorkflowException when nobody in the tenant can approve it.
     */
    public function generateSteps(ExceptionRequest $exception): void
    {
        $offset = (int) $exception->approvalSteps()->max('step_order');
        if ($offset > 0) {
            $this->skipPendingSteps($exception, 'Superseded: approval flow re-evaluated.');
        }

        $rule  = $this->findMatchingRule($exception);
        $steps = $rule
            ? $this->buildStepsFromRule($rule, $exception)
            : $this->buildFallbackSteps($exception);

        // Drop steps nobody can ever decide (no user and no role group)
        $steps = array_values(array_filter(
            $steps,
            fn (array $s) => ! empty($s['approver_id']) || ! empty($s['group_id'])
        ));

        if (empty($steps)) {
            $adminId = $this->findFirstUserByRole($exception->tenant_id, User::ROLE_TENANT_ADMIN, $exception->requester_id);
            if (! $adminId) {
                throw new WorkflowException(__('No eligible approvers exist in this organization for this request. Ask your administrator to add approvers.'));
            }
            $steps[] = ['approver_type' => 'role', 'approver_id' => $adminId, 'group_id' => User::ROLE_TENANT_ADMIN, 'timeout_hours' => 48];
        }

        foreach ($steps as $index => $stepData) {
            $order = $offset + $index + 1;

            $approvers = ! empty($stepData['is_quorum']) && ($stepData['quorum_required_count'] ?? 0) > 1
                ? $this->resolveQuorum($exception, $stepData)
                : [$stepData['approver_id'] ?? null];

            foreach ($approvers as $approverId) {
                ApprovalStep::create([
                    'exception_request_id' => $exception->id,
                    'step_order'           => $order,
                    'approver_type'        => $stepData['approver_type'],
                    'approver_id'          => $approverId,
                    'group_id'             => $stepData['group_id'] ?? null,
                    'state'                => ApprovalStep::STATE_PENDING,
                    'timeout_hours'        => $stepData['timeout_hours'] ?? 24,
                    'escalate_to_id'       => $stepData['escalate_to_id'] ?? null,
                    'is_quorum'            => count($approvers) > 1,
                    'quorum_required_count'=> count($approvers) > 1 ? count($approvers) : null,
                ]);
            }
        }
    }

    /**
     * N distinct approvers for a quorum step: users of the role first, topped
     * up with tenant admins. Never the requester.
     *
     * @return string[]
     */
    protected function resolveQuorum(ExceptionRequest $exception, array $stepData): array
    {
        $needed = (int) $stepData['quorum_required_count'];
        $role   = $stepData['group_id'] ?? User::ROLE_SECURITY_REVIEWER;

        $ids = $this->findUsersByRole($exception->tenant_id, $role, [$exception->requester_id], $needed);
        if (count($ids) < $needed) {
            $ids = array_merge($ids, $this->findUsersByRole(
                $exception->tenant_id,
                User::ROLE_TENANT_ADMIN,
                array_merge($ids, [$exception->requester_id]),
                $needed - count($ids)
            ));
        }

        if (count($ids) < $needed) {
            throw new WorkflowException(__('The approval rule requires a quorum of :needed (:role), but only :count eligible approver(s) exist. Ask your administrator to add approvers.', [
                'needed' => $needed,
                'role'   => __(ucfirst(str_replace('_', ' ', $role))),
                'count'  => count($ids),
            ]));
        }

        return $ids;
    }

    /** @return string[] */
    protected function findUsersByRole(string $tenantId, string $role, array $exclude, int $limit): array
    {
        return User::where('tenant_id', $tenantId)
                   ->where('role', $role)
                   ->where('is_active', true)
                   ->whereNotIn('id', array_filter($exclude))
                   ->orderBy('created_at')
                   ->limit($limit)
                   ->pluck('id')
                   ->all();
    }

    /**
     * Find the highest-priority matching rule for the exception.
     */
    protected function findMatchingRule(ExceptionRequest $exception): ?ApprovalRule
    {
        $rules = ApprovalRule::where('tenant_id', $exception->tenant_id)
                             ->where('is_active', true)
                             ->orderBy('priority', 'asc')
                             ->get();

        foreach ($rules as $rule) {
            if ($this->ruleMatches($rule, $exception)) {
                return $rule;
            }
        }

        return null;
    }

    protected function ruleMatches(ApprovalRule $rule, ExceptionRequest $exception): bool
    {
        foreach ($rule->conditions ?? [] as $field => $value) {
            $actual = match ($field) {
                'risk_level'         => $exception->getRiskLevel(),
                'type'               => $exception->type,
                'environment'        => $exception->environment,
                'criticality'        => $exception->criticality,
                'is_break_glass'     => (bool) $exception->is_break_glass,
                'has_vendor'         => ! is_null($exception->vendor_id),
                default              => null,
            };

            // Support array of allowed values or single value
            $allowed = is_array($value) ? $value : [$value];

            if ($actual === null || ! in_array($actual, $allowed, true)) {
                return false;
            }
        }

        return true;
    }

    protected function buildStepsFromRule(ApprovalRule $rule, ExceptionRequest $exception): array
    {
        $steps = [];

        foreach ($rule->steps_config ?? [] as $config) {
            $steps[] = [
                'approver_type'        => $config['approver_type'],
                'approver_id'          => $this->resolveApproverId($config, $exception),
                'group_id'             => $config['approver_type'] === 'role' ? ($config['role'] ?? null) : null,
                'timeout_hours'        => $config['timeout_hours'] ?? 24,
                'escalate_to_id'       => $config['escalate_to_id'] ?? null,
                'is_quorum'            => $config['is_quorum'] ?? false,
                'quorum_required_count'=> $config['quorum_required_count'] ?? null,
            ];
        }

        return $steps;
    }

    protected function resolveApproverId(array $config, ExceptionRequest $exception): ?string
    {
        $id = match ($config['approver_type']) {
            'user'          => $config['approver_id'] ?? null,
            'dynamic_owner' => $exception->asset?->owner_id,
            'role'          => $this->findFirstUserByRole($exception->tenant_id, $config['role'] ?? User::ROLE_MANAGER, $exception->requester_id),
            default         => null,
        };

        // Never route a step to the requester (self-approval is prohibited)
        return $id === $exception->requester_id ? null : $id;
    }

    protected function findFirstUserByRole(string $tenantId, string $role, ?string $excludeUserId = null): ?string
    {
        return User::where('tenant_id', $tenantId)
                   ->where('role', $role)
                   ->where('is_active', true)
                   ->when($excludeUserId, fn ($q) => $q->where('id', '!=', $excludeUserId))
                   ->orderBy('created_at')
                   ->value('id');
    }

    /**
     * Fallback: Manager + Security Reviewer (applies when no rule matches)
     */
    protected function buildFallbackSteps(ExceptionRequest $exception): array
    {
        $managerId  = $exception->requester?->manager_id;
        $securityId = $this->findFirstUserByRole($exception->tenant_id, User::ROLE_SECURITY_REVIEWER, $exception->requester_id);

        $steps = [];

        if ($managerId && $managerId !== $exception->requester_id) {
            $steps[] = ['approver_type' => 'user', 'approver_id' => $managerId, 'timeout_hours' => 24];
        }

        if ($securityId) {
            $steps[] = ['approver_type' => 'role', 'approver_id' => $securityId, 'group_id' => User::ROLE_SECURITY_REVIEWER, 'timeout_hours' => 48];
        }

        return $steps;
    }

    // -----------------------------------------------------------------------
    // Authorization helpers
    // -----------------------------------------------------------------------

    /**
     * Steps the user can decide right now: pending, assigned to them (or to
     * their role when unassigned), current in the sequence, on an exception
     * of their tenant awaiting approval, and not requested by themselves.
     */
    public function actionableStepsQuery(User $user): Builder
    {
        return ApprovalStep::query()
            ->where('approval_steps.state', ApprovalStep::STATE_PENDING)
            ->where(function ($q) use ($user) {
                $q->where('approver_id', $user->id)
                  ->orWhere(fn ($q) => $q->whereNull('approver_id')->where('group_id', $user->role));
            })
            ->whereHas('exceptionRequest', fn ($q) => $q
                ->where('tenant_id', $user->tenant_id)
                ->where('state', ExceptionRequest::STATE_AWAITING_APPROVAL)
                ->where('requester_id', '!=', $user->id))
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                  ->from('approval_steps as earlier')
                  ->whereColumn('earlier.exception_request_id', 'approval_steps.exception_request_id')
                  ->where('earlier.state', ApprovalStep::STATE_PENDING)
                  ->whereColumn('earlier.step_order', '<', 'approval_steps.step_order');
            });
    }

    public function canDecide(User $user, ApprovalStep $step): bool
    {
        return $this->actionableStepsQuery($user)->whereKey($step->id)->exists();
    }

    // -----------------------------------------------------------------------
    // Decision processing
    // -----------------------------------------------------------------------

    /**
     * Process an approval decision on a specific step.
     * Returns the next state for the ExceptionRequest.
     */
    public function processDecision(
        ApprovalStep $step,
        string       $decision, // 'approve' or 'reject'
        User         $decidedBy,
        ?string      $comment = null
    ): string {
        if ($step->state !== ApprovalStep::STATE_PENDING) {
            throw new WorkflowException(__('This approval step has already been decided.'));
        }

        $exception = $step->exceptionRequest;

        // CRITICAL RULE: Requester cannot approve their own request
        if ($decidedBy->id === $exception->requester_id) {
            throw new WorkflowException(__('Self-approval is prohibited. A requester cannot approve their own exception request.'));
        }

        if ($exception->state !== ExceptionRequest::STATE_AWAITING_APPROVAL) {
            throw new WorkflowException(__('This exception is not awaiting approval.'));
        }

        $earlierPending = $exception->approvalSteps()
            ->where('step_order', '<', $step->step_order)
            ->where('state', ApprovalStep::STATE_PENDING)
            ->exists();
        if ($earlierPending) {
            throw new WorkflowException(__('Previous approval steps must be decided first.'));
        }

        $isLastStep = ! $exception->approvalSteps()
            ->where('id', '!=', $step->id)
            ->where('state', ApprovalStep::STATE_PENDING)
            ->exists();

        // Blocking condition is checked BEFORE recording the decision so that a
        // failed final approval leaves no half-applied state behind.
        if ($decision === 'approve' && $isLastStep
            && $exception->requiresCompensatingControls() && ! $exception->compensating_controls_met) {
            throw new WorkflowException(
                __('Cannot approve: this exception requires verified compensating controls (risk level High/Critical).')
            );
        }

        $step->update([
            'state'       => $decision === 'approve' ? ApprovalStep::STATE_APPROVED : ApprovalStep::STATE_REJECTED,
            'decided_at'  => now(),
            'decided_by'  => $decidedBy->id,
            'comment'     => $comment,
        ]);

        if ($decision === 'reject') {
            $this->skipPendingSteps($exception, 'Skipped: request rejected at step ' . $step->step_order . '.');
            return ExceptionRequest::STATE_REJECTED;
        }

        return $isLastStep
            ? ExceptionRequest::STATE_APPROVED
            : ExceptionRequest::STATE_AWAITING_APPROVAL; // still in progress
    }

    /**
     * Mark every remaining pending step as skipped (after reject / revoke).
     */
    public function skipPendingSteps(ExceptionRequest $exception, string $comment): void
    {
        $exception->approvalSteps()
            ->where('state', ApprovalStep::STATE_PENDING)
            ->update(['state' => ApprovalStep::STATE_SKIPPED, 'comment' => $comment, 'updated_at' => now()]);
    }
}
