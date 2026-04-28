<?php

namespace App\Services;

use App\Models\ApprovalRule;
use App\Models\ApprovalStep;
use App\Models\ExceptionRequest;
use App\Models\User;

/**
 * Approval Engine - Evaluates approval rules and generates ApprovalStep records.
 *
 * Rules are evaluated by priority (ascending). The first matching rule wins.
 * If no rule matches, a fallback rule is applied (Manager + Security).
 *
 * In MVP: 4 hardcoded default rules are seeded per tenant.
 * In V1: The visual rule builder allows tenants to configure their own rules.
 */
class ApprovalEngine
{
    /**
     * Evaluate rules for a given exception and generate the approval steps.
     */
    public function generateSteps(ExceptionRequest $exception): void
    {
        // Delete any previously generated steps (e.g., after risk override)
        $exception->approvalSteps()->delete();

        $rule  = $this->findMatchingRule($exception);
        $steps = $rule
            ? $this->buildStepsFromRule($rule, $exception)
            : $this->buildFallbackSteps($exception);

        foreach ($steps as $order => $stepData) {
            ApprovalStep::create([
                'exception_request_id' => $exception->id,
                'step_order'           => $order + 1,
                'approver_type'        => $stepData['approver_type'],
                'approver_id'          => $stepData['approver_id'] ?? null,
                'group_id'             => $stepData['group_id'] ?? null,
                'state'                => ApprovalStep::STATE_PENDING,
                'timeout_hours'        => $stepData['timeout_hours'] ?? 24,
                'escalate_to_id'       => $stepData['escalate_to_id'] ?? null,
                'is_quorum'            => $stepData['is_quorum'] ?? false,
                'quorum_required_count'=> $stepData['quorum_required_count'] ?? null,
            ]);
        }
    }

    /**
     * Find the highest-priority matching rule for the exception.
     */
    protected function findMatchingRule(ExceptionRequest $exception): ?ApprovalRule
    {
        $rules = ApprovalRule::where('is_active', true)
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
        $conditions = $rule->conditions;

        foreach ($conditions as $field => $value) {
            $actual = match ($field) {
                'risk_level'         => $exception->getRiskLevel(),
                'type'               => $exception->type,
                'environment'        => $exception->environment,
                'criticality'        => $exception->criticality,
                'is_break_glass'     => $exception->is_break_glass,
                'has_vendor'         => !is_null($exception->vendor_id),
                default              => null,
            };

            // Support array of allowed values or single value
            $allowed = is_array($value) ? $value : [$value];

            if ($actual === null || !in_array($actual, $allowed, true)) {
                return false;
            }
        }

        return true;
    }

    protected function buildStepsFromRule(ApprovalRule $rule, ExceptionRequest $exception): array
    {
        $stepsConfig = $rule->steps_config;
        $steps       = [];

        foreach ($stepsConfig as $config) {
            $step = [
                'approver_type'        => $config['approver_type'],
                'timeout_hours'        => $config['timeout_hours'] ?? 24,
                'is_quorum'            => $config['is_quorum'] ?? false,
                'quorum_required_count'=> $config['quorum_required_count'] ?? null,
            ];

            // Resolve dynamic approvers
            $step['approver_id'] = $this->resolveApproverId($config, $exception);

            $steps[] = $step;
        }

        return $steps;
    }

    protected function resolveApproverId(array $config, ExceptionRequest $exception): ?string
    {
        return match ($config['approver_type']) {
            'user'          => $config['approver_id'] ?? null,
            'dynamic_owner' => $exception->asset?->owner_id,
            'role'          => $this->findFirstUserByRole($exception->tenant_id, $config['role'] ?? 'manager'),
            default         => null,
        };
    }

    protected function findFirstUserByRole(string $tenantId, string $role): ?string
    {
        return User::where('tenant_id', $tenantId)
                   ->where('role', $role)
                   ->where('is_active', true)
                   ->value('id');
    }

    /**
     * Fallback: Manager + Security Reviewer (applies when no rule matches)
     */
    protected function buildFallbackSteps(ExceptionRequest $exception): array
    {
        $managerId    = $exception->requester?->manager_id;
        $securityId   = $this->findFirstUserByRole($exception->tenant_id, User::ROLE_SECURITY_REVIEWER);

        $steps = [];

        if ($managerId) {
            $steps[] = [
                'approver_type' => 'user',
                'approver_id'   => $managerId,
                'timeout_hours' => 24,
            ];
        }

        if ($securityId) {
            $steps[] = [
                'approver_type' => 'role',
                'approver_id'   => $securityId,
                'timeout_hours' => 48,
            ];
        }

        return $steps;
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
            throw new \RuntimeException("Step {$step->id} is not pending.");
        }

        // CRITICAL RULE: Requester cannot approve their own request
        $requesterId = $step->exceptionRequest->requester_id;
        if ($decidedBy->id === $requesterId) {
            throw new \RuntimeException('Self-approval is prohibited. A requester cannot approve their own exception request.');
        }

        $step->update([
            'state'       => $decision === 'approve' ? ApprovalStep::STATE_APPROVED : ApprovalStep::STATE_REJECTED,
            'decided_at'  => now(),
            'decided_by'  => $decidedBy->id,
            'comment'     => $comment,
        ]);

        if ($decision === 'reject') {
            return ExceptionRequest::STATE_REJECTED;
        }

        // Check if there's a next pending step
        $nextStep = $step->exceptionRequest
                         ->approvalSteps()
                         ->where('step_order', '>', $step->step_order)
                         ->where('state', ApprovalStep::STATE_PENDING)
                         ->first();

        if ($nextStep) {
            return ExceptionRequest::STATE_AWAITING_APPROVAL; // still in progress
        }

        // All steps approved - check blocking conditions
        $exception = $step->exceptionRequest;
        if ($exception->requiresCompensatingControls() && !$exception->compensating_controls_met) {
            throw new \RuntimeException(
                'Cannot approve: this exception requires verified compensating controls (risk level High/Critical).'
            );
        }

        return ExceptionRequest::STATE_APPROVED;
    }
}
