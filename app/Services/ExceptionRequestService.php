<?php

namespace App\Services;

use App\Exceptions\WorkflowException;
use App\Models\ApprovalStep;
use App\Models\AuditLog;
use App\Models\CompensatingControl;
use App\Models\ExceptionRequest;
use App\Models\ExtensionRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ExceptionRequestService - Core orchestrator for the exception lifecycle.
 *
 * All state transitions MUST go through this service to ensure:
 * - Audit log entries are always created
 * - State transition rules are enforced
 * - Side effects (step generation, control tracking) are triggered consistently
 */
class ExceptionRequestService
{
    public function __construct(
        protected ApprovalEngine    $approvalEngine,
        protected RiskScoringService $riskScoring,
    ) {}

    // -----------------------------------------------------------------------
    // Create
    // -----------------------------------------------------------------------

    public function create(array $data, User $requester): ExceptionRequest
    {
        return DB::transaction(function () use ($data, $requester) {
            $controls = $data['compensating_controls'] ?? [];
            unset($data['compensating_controls']);

            $data['requester_id']       = $requester->id;
            $data['tenant_id']          = $requester->tenant_id;
            $data['state']              = ExceptionRequest::STATE_DRAFT;
            $data['origin']             = $data['origin'] ?? 'manual';
            $data['is_break_glass']     = ($data['type'] ?? null) === ExceptionRequest::TYPE_BREAK_GLASS;
            $data['human_readable_id']  = ExceptionRequest::generateHumanReadableId($requester->tenant_id);

            // Calculate duration
            $start = Carbon::parse($data['date_start'])->startOfDay();
            $end   = Carbon::parse($data['date_end'])->startOfDay();
            $data['duration_days'] = (int) abs($start->diffInDays($end));

            // Apply tenant's default max_extensions if not specified
            if (! isset($data['max_extensions'])) {
                $data['max_extensions'] = $requester->tenant->max_extensions_default ?? 2;
            }

            $exception = ExceptionRequest::create($data);

            foreach ($controls as $control) {
                $exception->compensatingControls()->create([
                    'type'        => $control['type'],
                    'description' => $control['description'],
                    'owner_id'    => $requester->id,
                    'status'      => CompensatingControl::STATUS_PLANNED,
                ]);
            }

            // Calculate risk score
            $exception->load('asset', 'vendor');
            $assessment = $this->riskScoring->calculate($exception);

            // Break-glass: automatically set max risk
            if ($exception->is_break_glass) {
                $exception->update(['risk_score' => 100, 'criticality' => 'critical']);
                $assessment->update(['total_score' => 100, 'risk_level' => 'critical']);
            }

            $exception->update([
                'compensating_controls_required' => $exception->requiresCompensatingControls(),
            ]);

            AuditLog::record(
                tenantId:   $requester->tenant_id,
                entityType: 'exception_request',
                entityId:   $exception->id,
                action:     'created',
                actorId:    $requester->id,
                newValue:   $exception->refresh()->toArray(),
            );

            return $exception;
        });
    }

    // -----------------------------------------------------------------------
    // Submit (Draft → Awaiting approval)
    // -----------------------------------------------------------------------

    public function submit(ExceptionRequest $exception, User $actor): ExceptionRequest
    {
        $this->assertTransition($exception, ExceptionRequest::STATE_SUBMITTED);
        $this->assertActor($exception, $actor);

        // Break-glass: bypass standard flow, auto-approve and skip to Approved
        if ($exception->is_break_glass) {
            return $this->activateBreakGlass($exception, $actor);
        }

        if ($exception->requiresCompensatingControls() && $exception->compensatingControls()->doesntExist()) {
            throw new WorkflowException(
                'High/Critical risk exceptions must propose at least one compensating control before submission.'
            );
        }

        return DB::transaction(function () use ($exception, $actor) {
            $oldState = $exception->state;

            $exception->update([
                'state'          => ExceptionRequest::STATE_SUBMITTED,
                'previous_state' => $oldState,
                'submitted_at'   => now(),
            ]);

            // Generate approval steps (throws if nobody can approve)
            $exception->load('asset', 'requester');
            $this->approvalEngine->generateSteps($exception);

            // No automated pre-checks in the MVP: go straight to the approval queue
            $exception->update([
                'state'          => ExceptionRequest::STATE_AWAITING_APPROVAL,
                'previous_state' => ExceptionRequest::STATE_SUBMITTED,
            ]);

            AuditLog::record(
                tenantId:   $actor->tenant_id,
                entityType: 'exception_request',
                entityId:   $exception->id,
                action:     'state_transition',
                actorId:    $actor->id,
                oldValue:   ['state' => $oldState],
                newValue:   ['state' => $exception->state],
            );

            return $exception->refresh();
        });
    }

    // -----------------------------------------------------------------------
    // Approval decision (delegates the step logic to the engine)
    // -----------------------------------------------------------------------

    public function decide(ApprovalStep $step, User $actor, string $decision, ?string $comment = null): ExceptionRequest
    {
        return DB::transaction(function () use ($step, $actor, $decision, $comment) {
            $exception = $step->exceptionRequest()->lockForUpdate()->firstOrFail();
            $step->setRelation('exceptionRequest', $exception);

            $nextState = $this->approvalEngine->processDecision($step, $decision, $actor, $comment);
            $oldState  = $exception->state;

            if ($nextState !== $oldState) {
                $updates = ['state' => $nextState, 'previous_state' => $oldState];
                if ($nextState === ExceptionRequest::STATE_APPROVED) {
                    $updates['approved_at'] = now();
                }
                $exception->update($updates);
            }

            AuditLog::record(
                tenantId:   $actor->tenant_id,
                entityType: 'exception_request',
                entityId:   $exception->id,
                action:     'approval_decision',
                actorId:    $actor->id,
                oldValue:   ['state' => $oldState, 'step' => $step->step_order, 'decision' => 'pending'],
                newValue:   ['state' => $nextState, 'step' => $step->step_order, 'decision' => $decision, 'reason' => $comment],
            );

            return $exception->refresh();
        });
    }

    public function delegate(ApprovalStep $step, User $actor, User $delegatee, ?string $comment = null): ApprovalStep
    {
        if ($delegatee->id === $actor->id) {
            throw new WorkflowException('You cannot delegate a step to yourself.');
        }
        if ($delegatee->tenant_id !== $actor->tenant_id || ! $delegatee->is_active || ! $delegatee->canApprove()) {
            throw new WorkflowException('The selected user cannot approve exception requests.');
        }
        if ($delegatee->id === $step->exceptionRequest->requester_id) {
            throw new WorkflowException('A step cannot be delegated to the requester of the exception.');
        }

        return DB::transaction(function () use ($step, $actor, $delegatee, $comment) {
            $step->update([
                'state'        => ApprovalStep::STATE_DELEGATED,
                'delegated_to' => $delegatee->id,
                'decided_by'   => $actor->id,
                'decided_at'   => now(),
                'comment'      => $comment,
            ]);

            $newStep = ApprovalStep::create([
                'exception_request_id' => $step->exception_request_id,
                'step_order'           => $step->step_order, // same position in the sequence
                'approver_type'        => 'user',
                'approver_id'          => $delegatee->id,
                'state'                => ApprovalStep::STATE_PENDING,
                'timeout_hours'        => $step->timeout_hours,
                'escalate_to_id'       => $step->escalate_to_id,
            ]);

            AuditLog::record(
                tenantId:   $actor->tenant_id,
                entityType: 'exception_request',
                entityId:   $step->exception_request_id,
                action:     'step_delegated',
                actorId:    $actor->id,
                newValue:   ['step' => $step->step_order, 'delegated_to' => $delegatee->id, 'delegatee_name' => $delegatee->name, 'reason' => $comment],
            );

            return $newStep;
        });
    }

    // -----------------------------------------------------------------------
    // Break-glass activation (immediate auto-approval) and post-hoc review
    // -----------------------------------------------------------------------

    protected function activateBreakGlass(ExceptionRequest $exception, User $actor): ExceptionRequest
    {
        return DB::transaction(function () use ($exception, $actor) {
            $exception->update([
                'state'          => ExceptionRequest::STATE_APPROVED,
                'previous_state' => ExceptionRequest::STATE_DRAFT,
                'submitted_at'   => now(),
                'approved_at'    => now(),
            ]);

            AuditLog::record(
                tenantId:   $actor->tenant_id,
                entityType: 'exception_request',
                entityId:   $exception->id,
                action:     'break_glass_activated',
                actorId:    $actor->id,
                oldValue:   ['state' => ExceptionRequest::STATE_DRAFT],
                newValue:   ['state' => ExceptionRequest::STATE_APPROVED, 'review_sla_hours' => 24],
            );

            return $exception->refresh();
        });
    }

    public function reviewBreakGlass(ExceptionRequest $exception, User $actor, bool $incident, string $notes): ExceptionRequest
    {
        if (! $exception->needsBreakGlassReview()) {
            throw new WorkflowException('This exception has no pending break-glass review.');
        }
        if ($actor->id === $exception->requester_id) {
            throw new WorkflowException('The requester cannot review their own break-glass activation.');
        }

        return DB::transaction(function () use ($exception, $actor, $incident, $notes) {
            $exception->update([
                'break_glass_reviewed_at'   => now(),
                'break_glass_reviewer_id'   => $actor->id,
                'break_glass_incident_flag' => $incident,
            ]);

            AuditLog::record(
                tenantId:   $actor->tenant_id,
                entityType: 'exception_request',
                entityId:   $exception->id,
                action:     'break_glass_reviewed',
                actorId:    $actor->id,
                newValue:   ['incident_flag' => $incident, 'reason' => $notes],
            );

            return $exception->refresh();
        });
    }

    // -----------------------------------------------------------------------
    // Compensating controls
    // -----------------------------------------------------------------------

    public function addControl(ExceptionRequest $exception, User $actor, array $data): CompensatingControl
    {
        if ($exception->isTerminal() || in_array($exception->state, [ExceptionRequest::STATE_REJECTED, ExceptionRequest::STATE_EXPIRED], true)) {
            throw new WorkflowException('Controls cannot be added to a finished exception.');
        }

        return DB::transaction(function () use ($exception, $actor, $data) {
            $control = $exception->compensatingControls()->create([
                'type'        => $data['type'],
                'description' => $data['description'],
                'owner_id'    => $actor->id,
                'status'      => CompensatingControl::STATUS_PLANNED,
            ]);

            // A new unverified control means the set is no longer fully met
            $exception->update(['compensating_controls_met' => false]);

            AuditLog::record(
                tenantId:   $actor->tenant_id,
                entityType: 'exception_request',
                entityId:   $exception->id,
                action:     'control_added',
                actorId:    $actor->id,
                newValue:   ['control_id' => $control->id, 'type' => $control->type, 'description' => $control->description],
            );

            return $control;
        });
    }

    public function verifyControl(CompensatingControl $control, User $actor): CompensatingControl
    {
        $exception = $control->exceptionRequest;

        if ($control->status === CompensatingControl::STATUS_VERIFIED) {
            throw new WorkflowException('This control is already verified.');
        }
        if ($actor->id === $exception->requester_id) {
            throw new WorkflowException('The requester cannot verify their own compensating controls.');
        }

        return DB::transaction(function () use ($control, $exception, $actor) {
            $control->update([
                'status'      => CompensatingControl::STATUS_VERIFIED,
                'verified_at' => now(),
                'verified_by' => $actor->id,
            ]);

            $allVerified = $exception->compensatingControls()
                ->where('status', '!=', CompensatingControl::STATUS_VERIFIED)
                ->doesntExist();

            $exception->update(['compensating_controls_met' => $allVerified]);

            AuditLog::record(
                tenantId:   $actor->tenant_id,
                entityType: 'exception_request',
                entityId:   $exception->id,
                action:     'control_verified',
                actorId:    $actor->id,
                newValue:   ['control_id' => $control->id, 'all_controls_met' => $allVerified],
            );

            return $control->refresh();
        });
    }

    // -----------------------------------------------------------------------
    // Revoke
    // -----------------------------------------------------------------------

    public function revoke(ExceptionRequest $exception, User $actor, string $reason): ExceptionRequest
    {
        if (! $exception->canBeRevoked()) {
            throw new WorkflowException("An exception in state '{$exception->state}' cannot be revoked.");
        }

        return DB::transaction(function () use ($exception, $actor, $reason) {
            $oldState = $exception->state;

            $exception->update([
                'state'          => ExceptionRequest::STATE_REVOKED,
                'previous_state' => $oldState,
                'revoked_at'     => now(),
                'revoked_by'     => $actor->id,
                'revoked_reason' => $reason,
            ]);

            $this->approvalEngine->skipPendingSteps($exception, 'Skipped: exception revoked.');
            $exception->extensionRequests()
                ->where('state', ExtensionRequest::STATE_PENDING)
                ->update(['state' => ExtensionRequest::STATE_REJECTED, 'rejected_by' => $actor->id, 'reviewed_at' => now()]);

            AuditLog::record(
                tenantId:   $actor->tenant_id,
                entityType: 'exception_request',
                entityId:   $exception->id,
                action:     'revoked',
                actorId:    $actor->id,
                oldValue:   ['state' => $oldState],
                newValue:   ['state' => ExceptionRequest::STATE_REVOKED, 'reason' => $reason],
            );

            return $exception->refresh();
        });
    }

    // -----------------------------------------------------------------------
    // Close (evidence required for high/critical)
    // -----------------------------------------------------------------------

    public function close(ExceptionRequest $exception, User $actor, ?string $closureEvidence = null): ExceptionRequest
    {
        $this->assertTransition($exception, ExceptionRequest::STATE_CLOSED);

        if ($exception->requiresCompensatingControls() && empty($closureEvidence)) {
            throw new WorkflowException('Closure evidence is required for High/Critical exceptions.');
        }

        return DB::transaction(function () use ($exception, $actor, $closureEvidence) {
            $oldState = $exception->state;

            $exception->update([
                'state'            => ExceptionRequest::STATE_CLOSED,
                'previous_state'   => $oldState,
                'closed_at'        => now(),
                'closed_by'        => $actor->id,
                'closure_evidence' => $closureEvidence,
            ]);

            AuditLog::record(
                tenantId:   $actor->tenant_id,
                entityType: 'exception_request',
                entityId:   $exception->id,
                action:     'closed',
                actorId:    $actor->id,
                oldValue:   ['state' => $oldState],
                newValue:   ['state' => ExceptionRequest::STATE_CLOSED],
            );

            return $exception->refresh();
        });
    }

    // -----------------------------------------------------------------------
    // Extensions
    // -----------------------------------------------------------------------

    public function requestExtension(ExceptionRequest $exception, User $actor, array $data): ExtensionRequest
    {
        if (! in_array($exception->state, [ExceptionRequest::STATE_APPROVED, ExceptionRequest::STATE_EXPIRING_SOON], true)) {
            throw new WorkflowException('Extensions can only be requested for active exceptions.');
        }

        $newEnd = Carbon::parse($data['new_date_end'])->startOfDay();
        if ($newEnd->lte($exception->date_end)) {
            throw new WorkflowException('The new end date must be later than the current end date.');
        }
        if ($exception->type === ExceptionRequest::TYPE_SHADOW_IT
            && $exception->date_start->diffInDays($newEnd) > 90) {
            throw new WorkflowException('Shadow IT exceptions cannot exceed 90 days in total.');
        }

        return DB::transaction(function () use ($exception, $actor, $data, $newEnd) {
            $extension = $exception->extensionRequests()->create([
                'requested_by'             => $actor->id,
                'new_date_end'             => $newEnd,
                'reason'                   => $data['reason'],
                'risk_delta_justification' => $data['risk_delta_justification'] ?? null,
                'state'                    => ExtensionRequest::STATE_PENDING,
                // Past the allowed number of extensions a security reviewer must re-approve
                'is_reapproval_required'   => $exception->extensions_used >= $exception->max_extensions,
            ]);

            $oldState = $exception->state;
            $exception->update([
                'state'          => ExceptionRequest::STATE_EXTENSION_REQUESTED,
                'previous_state' => $oldState,
            ]);

            AuditLog::record(
                tenantId:   $actor->tenant_id,
                entityType: 'exception_request',
                entityId:   $exception->id,
                action:     'extension_requested',
                actorId:    $actor->id,
                oldValue:   ['state' => $oldState, 'date_end' => $exception->date_end->toDateString()],
                newValue:   ['state' => ExceptionRequest::STATE_EXTENSION_REQUESTED, 'new_date_end' => $newEnd->toDateString(), 'reason' => $data['reason']],
            );

            return $extension;
        });
    }

    public function decideExtension(ExtensionRequest $extension, User $actor, string $decision, ?string $comment = null): ExceptionRequest
    {
        $exception = $extension->exceptionRequest;

        if ($extension->state !== ExtensionRequest::STATE_PENDING
            || $exception->state !== ExceptionRequest::STATE_EXTENSION_REQUESTED) {
            throw new WorkflowException('This extension request has already been decided.');
        }
        if ($actor->id === $exception->requester_id || $actor->id === $extension->requested_by) {
            throw new WorkflowException('You cannot decide on your own extension request.');
        }
        if ($extension->is_reapproval_required && ! $actor->hasRole(User::ROLE_SECURITY_REVIEWER, User::ROLE_TENANT_ADMIN)) {
            throw new WorkflowException('The extension limit was exceeded: a Security Reviewer must re-approve it.');
        }

        return DB::transaction(function () use ($extension, $exception, $actor, $decision, $comment) {
            $approve  = $decision === 'approve';
            $oldEnd   = $exception->date_end->toDateString();
            $oldState = $exception->state;

            $extension->update([
                'state'       => $approve ? ExtensionRequest::STATE_APPROVED : ExtensionRequest::STATE_REJECTED,
                'approved_by' => $approve ? $actor->id : null,
                'rejected_by' => $approve ? null : $actor->id,
                'reviewed_at' => now(),
            ]);

            if ($approve) {
                $newEnd = $extension->new_date_end;
                $exception->update([
                    'date_end'        => $newEnd,
                    'duration_days'   => (int) $exception->date_start->diffInDays($newEnd),
                    'extensions_used' => $exception->extensions_used + 1,
                    'state'           => $newEnd->lte(today()->addDays(7))
                        ? ExceptionRequest::STATE_EXPIRING_SOON
                        : ExceptionRequest::STATE_APPROVED,
                    'previous_state'  => $oldState,
                ]);
            } else {
                $exception->update([
                    'state'          => $exception->previous_state ?: ExceptionRequest::STATE_APPROVED,
                    'previous_state' => $oldState,
                ]);
            }

            AuditLog::record(
                tenantId:   $actor->tenant_id,
                entityType: 'exception_request',
                entityId:   $exception->id,
                action:     $approve ? 'extension_approved' : 'extension_rejected',
                actorId:    $actor->id,
                oldValue:   ['state' => $oldState, 'date_end' => $oldEnd],
                newValue:   ['state' => $exception->state, 'date_end' => $exception->date_end->toDateString(), 'reason' => $comment],
            );

            return $exception->refresh();
        });
    }

    // -----------------------------------------------------------------------
    // Guards / helpers
    // -----------------------------------------------------------------------

    protected function assertTransition(ExceptionRequest $exception, string $targetState): void
    {
        if (! $exception->canTransitionTo($targetState)) {
            throw new WorkflowException(
                "Transition from '{$exception->state}' to '{$targetState}' is not allowed."
            );
        }
    }

    protected function assertActor(ExceptionRequest $exception, User $actor): void
    {
        // Only the requester (or a tenant admin) can submit a request
        if ($exception->requester_id !== $actor->id && ! $actor->isTenantAdmin()) {
            throw new WorkflowException('Access denied: you can only submit your own exception requests.');
        }
    }
}
