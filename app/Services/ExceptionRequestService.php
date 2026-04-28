<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\ExceptionRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * ExceptionRequestService - Core orchestrator for the exception lifecycle.
 *
 * All state transitions MUST go through this service to ensure:
 * - Audit log entries are always created
 * - State transition rules are enforced
 * - Side effects (notifications, step generation) are triggered consistently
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
            $data['requester_id']       = $requester->id;
            $data['tenant_id']          = $requester->tenant_id;
            $data['state']              = ExceptionRequest::STATE_DRAFT;
            $data['origin']             = $data['origin'] ?? 'manual';
            $data['human_readable_id']  = ExceptionRequest::generateHumanReadableId($requester->tenant_id);

            // Calculate duration
            $start = Carbon::parse($data['date_start']);
            $end   = Carbon::parse($data['date_end']);
            $data['duration_days'] = $start->diffInDays($end);

            // Apply tenant's default max_extensions if not specified
            if (!isset($data['max_extensions'])) {
                $data['max_extensions'] = $requester->tenant->max_extensions_default;
            }

            $exception = ExceptionRequest::create($data);

            // Calculate risk score
            $exception->load('asset', 'vendor');
            $this->riskScoring->calculate($exception);
            $exception->refresh();

            // Break-glass: automatically set max risk
            if ($exception->is_break_glass) {
                $exception->update([
                    'risk_score'  => 100,
                    'criticality' => 'critical',
                ]);
            }

            AuditLog::record(
                tenantId:   $requester->tenant_id,
                entityType: 'exception_request',
                entityId:   $exception->id,
                action:     'created',
                actorId:    $requester->id,
                newValue:   $exception->toArray(),
            );

            return $exception;
        });
    }

    // -----------------------------------------------------------------------
    // Submit (Draft → Submitted)
    // -----------------------------------------------------------------------

    public function submit(ExceptionRequest $exception, User $actor): ExceptionRequest
    {
        $this->assertTransition($exception, ExceptionRequest::STATE_SUBMITTED);
        $this->assertActor($exception, $actor, [ExceptionRequest::STATE_DRAFT]);

        // Break-glass: bypass standard flow, auto-approve and skip to Approved
        if ($exception->is_break_glass) {
            return $this->activateBreakGlass($exception, $actor);
        }

        return DB::transaction(function () use ($exception, $actor) {
            $oldState = $exception->state;

            $exception->update([
                'state'        => ExceptionRequest::STATE_SUBMITTED,
                'previous_state'=> $oldState,
                'submitted_at' => now(),
            ]);

            // Generate approval steps
            $this->approvalEngine->generateSteps($exception);

            // Transition to under_review immediately if no pre-check needed
            $exception->update(['state' => ExceptionRequest::STATE_UNDER_REVIEW]);

            // Activate first approval step
            $exception->update(['state' => ExceptionRequest::STATE_AWAITING_APPROVAL]);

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
    // Break-glass activation (immediate auto-approval)
    // -----------------------------------------------------------------------

    protected function activateBreakGlass(ExceptionRequest $exception, User $actor): ExceptionRequest
    {
        return DB::transaction(function () use ($exception, $actor) {
            $exception->update([
                'state'        => ExceptionRequest::STATE_APPROVED,
                'previous_state'=> ExceptionRequest::STATE_DRAFT,
                'submitted_at' => now(),
                'approved_at'  => now(),
            ]);

            AuditLog::record(
                tenantId:   $actor->tenant_id,
                entityType: 'exception_request',
                entityId:   $exception->id,
                action:     'break_glass_activated',
                actorId:    $actor->id,
                newValue:   ['auto_approved_at' => now()->toISOString(), 'review_sla_hours' => 24],
            );

            // Schedule post-hoc review (dispatched as a Job in production)
            // For MVP: tracked via break_glass_reviewed_at being null + scheduler watchdog
            return $exception->refresh();
        });
    }

    // -----------------------------------------------------------------------
    // Revoke
    // -----------------------------------------------------------------------

    public function revoke(ExceptionRequest $exception, User $actor, string $reason): ExceptionRequest
    {
        if ($exception->state === ExceptionRequest::STATE_CLOSED) {
            throw new \RuntimeException('Cannot revoke a closed exception.');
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
            throw new \RuntimeException(
                'Closure evidence is required for High/Critical exceptions.'
            );
        }

        return DB::transaction(function () use ($exception, $actor, $closureEvidence) {
            $exception->update([
                'state'            => ExceptionRequest::STATE_CLOSED,
                'previous_state'   => $exception->state,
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
                newValue:   ['state' => ExceptionRequest::STATE_CLOSED],
            );

            return $exception->refresh();
        });
    }

    // -----------------------------------------------------------------------
    // Extension request
    // -----------------------------------------------------------------------

    public function requestExtension(ExceptionRequest $exception, User $actor, array $data): \App\Models\ExtensionRequest
    {
        if (!$exception->isActive()) {
            throw new \RuntimeException('Extensions can only be requested for active exceptions.');
        }

        $isReapprovalRequired = ($exception->extensions_used >= $exception->max_extensions);

        $extension = $exception->extensionRequests()->create([
            'requested_by'           => $actor->id,
            'new_date_end'           => $data['new_date_end'],
            'reason'                 => $data['reason'],
            'risk_delta_justification'=> $data['risk_delta_justification'] ?? null,
            'state'                  => 'pending',
            'is_reapproval_required' => $isReapprovalRequired,
        ]);

        $exception->update(['state' => ExceptionRequest::STATE_EXTENSION_REQUESTED]);

        AuditLog::record(
            tenantId:   $actor->tenant_id,
            entityType: 'exception_request',
            entityId:   $exception->id,
            action:     'extension_requested',
            actorId:    $actor->id,
            newValue:   $extension->toArray(),
        );

        return $extension;
    }

    // -----------------------------------------------------------------------
    // Guards / helpers
    // -----------------------------------------------------------------------

    protected function assertTransition(ExceptionRequest $exception, string $targetState): void
    {
        if (!$exception->canTransitionTo($targetState)) {
            throw new \RuntimeException(
                "Transition from '{$exception->state}' to '{$targetState}' is not allowed."
            );
        }
    }

    protected function assertActor(ExceptionRequest $exception, User $actor, array $allowedStates): void
    {
        // Requester can only act on their own requests
        if ($actor->isRequester() && $exception->requester_id !== $actor->id) {
            throw new \RuntimeException('Access denied: you can only modify your own exception requests.');
        }
    }
}
