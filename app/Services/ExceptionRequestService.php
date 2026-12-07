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
        protected Notifier           $notifier,
    ) {}

    // -----------------------------------------------------------------------
    // Create
    // -----------------------------------------------------------------------

    public function create(array $data, User $requester): ExceptionRequest
    {
        $tenant = $requester->tenant;
        $open   = ExceptionRequest::where('tenant_id', $tenant->id)
            ->whereNotIn('state', [
                ExceptionRequest::STATE_CLOSED, ExceptionRequest::STATE_REJECTED,
                ExceptionRequest::STATE_REVOKED, ExceptionRequest::STATE_ARCHIVED, ExceptionRequest::STATE_EXPIRED,
            ])->count();
        if ($tenant->max_active_exceptions && $open >= $tenant->max_active_exceptions) {
            throw new WorkflowException(__('Your plan allows up to :max open exceptions.', ['max' => $tenant->max_active_exceptions]));
        }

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

            $this->recalculateRisk($exception);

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

    /**
     * Risk score, criticality and the "controls required" flag. A manual
     * override set by a reviewer takes precedence over the calculated score.
     */
    protected function recalculateRisk(ExceptionRequest $exception): void
    {
        $exception->load('asset', 'vendor');
        $assessment = $this->riskScoring->calculate($exception);

        if ($exception->is_break_glass) {
            // Break-glass is always maximum risk
            $exception->update(['risk_score' => 100, 'criticality' => 'critical']);
            $assessment->update(['total_score' => 100, 'risk_level' => 'critical']);
        } elseif ($exception->risk_score_manual_override !== null) {
            $exception->update(['criticality' => $exception->getRiskLevel()]);
        }

        $exception->update([
            'compensating_controls_required' => $exception->requiresCompensatingControls(),
        ]);
    }

    // -----------------------------------------------------------------------
    // Edit / delete drafts
    // -----------------------------------------------------------------------

    public function update(ExceptionRequest $exception, array $data, User $actor): ExceptionRequest
    {
        if ($exception->state !== ExceptionRequest::STATE_DRAFT) {
            throw new WorkflowException(__('Only drafts can be edited.'));
        }

        return DB::transaction(function () use ($exception, $data, $actor) {
            $controls = $data['compensating_controls'] ?? [];
            unset($data['compensating_controls']);

            $before = $exception->only(array_keys($data));

            $data['is_break_glass'] = $data['type'] === ExceptionRequest::TYPE_BREAK_GLASS;
            $data['duration_days']  = (int) abs(Carbon::parse($data['date_start'])->startOfDay()
                ->diffInDays(Carbon::parse($data['date_end'])->startOfDay()));
            // Optional fields left out of the form are cleared
            foreach (['technical_justification', 'asset_target_id', 'vendor_id', 'business_unit_id'] as $optional) {
                $data[$optional] = $data[$optional] ?? null;
            }

            $exception->update($data);

            foreach ($controls as $control) {
                $exception->compensatingControls()->create([
                    'type'        => $control['type'],
                    'description' => $control['description'],
                    'owner_id'    => $actor->id,
                    'status'      => CompensatingControl::STATUS_PLANNED,
                ]);
            }

            $this->recalculateRisk($exception);
            $exception->refresh();

            AuditLog::record(
                tenantId:   $actor->tenant_id,
                entityType: 'exception_request',
                entityId:   $exception->id,
                action:     'updated',
                actorId:    $actor->id,
                oldValue:   $this->jsonSafe($before),
                newValue:   $this->jsonSafe($exception->only(array_keys($before)) + ['risk_score' => $exception->risk_score, 'criticality' => $exception->criticality]),
            );

            return $exception;
        });
    }

    public function delete(ExceptionRequest $exception, User $actor): void
    {
        if ($exception->state !== ExceptionRequest::STATE_DRAFT) {
            throw new WorkflowException(__('Only drafts can be deleted. Submitted requests must be revoked instead.'));
        }

        DB::transaction(function () use ($exception, $actor) {
            $exception->delete(); // soft delete: kept for the audit trail

            AuditLog::record(
                tenantId:   $actor->tenant_id,
                entityType: 'exception_request',
                entityId:   $exception->id,
                action:     'deleted',
                actorId:    $actor->id,
                oldValue:   ['state' => ExceptionRequest::STATE_DRAFT, 'human_readable_id' => $exception->human_readable_id],
            );
        });
    }

    // -----------------------------------------------------------------------
    // Manual risk override (security reviewer / tenant admin)
    // -----------------------------------------------------------------------

    public function overrideRisk(ExceptionRequest $exception, User $actor, int $score, string $justification): ExceptionRequest
    {
        if ($exception->is_break_glass) {
            throw new WorkflowException(__('Break-glass exceptions always have maximum risk.'));
        }
        if (! in_array($exception->state, [ExceptionRequest::STATE_DRAFT, ExceptionRequest::STATE_AWAITING_APPROVAL], true)) {
            throw new WorkflowException(__('The risk can only be adjusted before the exception is approved.'));
        }
        if ($actor->id === $exception->requester_id) {
            throw new WorkflowException(__('The requester cannot adjust the risk of their own request.'));
        }

        return DB::transaction(function () use ($exception, $actor, $score, $justification) {
            $oldLevel = $exception->getRiskLevel();
            $oldScore = $exception->effectiveRiskScore();

            $exception->update([
                'risk_score_manual_override' => $score,
                'risk_override_reason'       => $justification,
            ]);
            $exception->update([
                'criticality'                    => $exception->getRiskLevel(),
                'compensating_controls_required' => $exception->requiresCompensatingControls(),
            ]);
            $exception->riskAssessment?->update([
                'manual_override'        => true,
                'override_justification' => $justification,
                'overridden_by'          => $actor->id,
            ]);

            AuditLog::record(
                tenantId:   $actor->tenant_id,
                entityType: 'exception_request',
                entityId:   $exception->id,
                action:     'risk_overridden',
                actorId:    $actor->id,
                oldValue:   ['risk_score' => $oldScore, 'risk_level' => $oldLevel],
                newValue:   ['risk_score' => $score, 'risk_level' => $exception->getRiskLevel(), 'reason' => $justification],
            );

            // A different risk level may need a different approval flow
            if ($exception->state === ExceptionRequest::STATE_AWAITING_APPROVAL && $oldLevel !== $exception->getRiskLevel()) {
                $exception->load('asset', 'requester');
                $this->approvalEngine->generateSteps($exception);
                $this->notifier->approvalPending($exception);
            }

            return $exception->refresh();
        });
    }

    // -----------------------------------------------------------------------
    // Attachments (evidence)
    // -----------------------------------------------------------------------

    public function addAttachment(ExceptionRequest $exception, User $actor, \Illuminate\Http\UploadedFile $file, array $data): \App\Models\Attachment
    {
        $path = $file->store("attachments/{$exception->tenant_id}/{$exception->id}", 'local');

        try {
            return DB::transaction(function () use ($exception, $actor, $file, $data, $path) {
                $attachment = $exception->attachments()->create([
                    'tenant_id'   => $exception->tenant_id,
                    'uploaded_by' => $actor->id,
                    'filename'    => mb_substr($file->getClientOriginalName(), 0, 255),
                    'disk_path'   => $path,
                    'mime_type'   => $file->getMimeType() ?? 'application/octet-stream',
                    'size_bytes'  => $file->getSize(),
                    'purpose'     => $data['purpose'],
                    'is_private'  => (bool) ($data['is_private'] ?? false),
                ]);

                if (! empty($data['control_id'])) {
                    $exception->compensatingControls()->whereKey($data['control_id'])
                        ->update(['evidence_attachment_id' => $attachment->id]);
                }

                AuditLog::record(
                    tenantId:   $actor->tenant_id,
                    entityType: 'exception_request',
                    entityId:   $exception->id,
                    action:     'attachment_added',
                    actorId:    $actor->id,
                    newValue:   [
                        'attachment_id' => $attachment->id,
                        'filename'      => $attachment->filename,
                        'purpose'       => $attachment->purpose,
                        'sha256'        => hash_file('sha256', $file->getRealPath()),
                    ],
                );

                return $attachment;
            });
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Storage::disk('local')->delete($path);
            throw $e;
        }
    }

    protected function jsonSafe(array $values): array
    {
        return array_map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : $v, $values);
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
                __('High/Critical risk exceptions must propose at least one compensating control before submission.')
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

            $this->notifier->approvalPending($exception);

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

            if ($nextState === ExceptionRequest::STATE_APPROVED) {
                $this->notifier->decided($exception, 'approved', $comment);
            } elseif ($nextState === ExceptionRequest::STATE_REJECTED) {
                $this->notifier->decided($exception, 'rejected', $comment);
            } elseif (! $exception->approvalSteps()
                ->where('step_order', $step->step_order)
                ->where('state', ApprovalStep::STATE_PENDING)
                ->exists()) {
                // This stage is complete (all quorum seats decided): notify the next one
                $this->notifier->approvalPending($exception);
            }

            return $exception->refresh();
        });
    }

    public function delegate(ApprovalStep $step, User $actor, User $delegatee, ?string $comment = null): ApprovalStep
    {
        if ($delegatee->id === $actor->id) {
            throw new WorkflowException(__('You cannot delegate a step to yourself.'));
        }
        if ($delegatee->tenant_id !== $actor->tenant_id || ! $delegatee->is_active || ! $delegatee->canApprove()) {
            throw new WorkflowException(__('The selected user cannot approve exception requests.'));
        }
        if ($delegatee->id === $step->exceptionRequest->requester_id) {
            throw new WorkflowException(__('A step cannot be delegated to the requester of the exception.'));
        }
        // Quorum: the same person cannot hold two seats of the same step
        $alreadyInStep = ApprovalStep::where('exception_request_id', $step->exception_request_id)
            ->where('step_order', $step->step_order)
            ->where('approver_id', $delegatee->id)
            ->whereIn('state', [ApprovalStep::STATE_PENDING, ApprovalStep::STATE_APPROVED])
            ->exists();
        if ($alreadyInStep) {
            throw new WorkflowException(__('The selected user is already an approver of this step.'));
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
                'is_quorum'            => $step->is_quorum,
                'quorum_required_count'=> $step->quorum_required_count,
            ]);

            AuditLog::record(
                tenantId:   $actor->tenant_id,
                entityType: 'exception_request',
                entityId:   $step->exception_request_id,
                action:     'step_delegated',
                actorId:    $actor->id,
                newValue:   ['step' => $step->step_order, 'delegated_to' => $delegatee->id, 'delegatee_name' => $delegatee->name, 'reason' => $comment],
            );

            $this->notifier->stepAssigned($step->exceptionRequest, $delegatee, [':name delegated an approval step to you.', ['name' => $actor->name]]);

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

            $this->notifier->breakGlassActivated($exception);

            return $exception->refresh();
        });
    }

    public function reviewBreakGlass(ExceptionRequest $exception, User $actor, bool $incident, string $notes): ExceptionRequest
    {
        if (! $exception->needsBreakGlassReview()) {
            throw new WorkflowException(__('This exception has no pending break-glass review.'));
        }
        if ($actor->id === $exception->requester_id) {
            throw new WorkflowException(__('The requester cannot review their own break-glass activation.'));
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
            throw new WorkflowException(__('Controls cannot be added to a finished exception.'));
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
            throw new WorkflowException(__('This control is already verified.'));
        }
        if ($actor->id === $exception->requester_id) {
            throw new WorkflowException(__('The requester cannot verify their own compensating controls.'));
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
            throw new WorkflowException(__('An exception in state ":state" cannot be revoked.', ['state' => __(ucfirst(str_replace('_', ' ', $exception->state)))]));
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

            $this->notifier->revoked($exception, $reason);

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
            throw new WorkflowException(__('Closure evidence is required for High/Critical exceptions.'));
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
            throw new WorkflowException(__('Extensions can only be requested for active exceptions.'));
        }

        $newEnd = Carbon::parse($data['new_date_end'])->startOfDay();
        if ($newEnd->lte($exception->date_end)) {
            throw new WorkflowException(__('The new end date must be later than the current end date.'));
        }
        if ($exception->type === ExceptionRequest::TYPE_SHADOW_IT
            && $exception->date_start->diffInDays($newEnd) > 90) {
            throw new WorkflowException(__('Shadow IT exceptions cannot exceed 90 days in total.'));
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

            $this->notifier->extensionRequested($exception, $newEnd->toDateString());

            return $extension;
        });
    }

    public function decideExtension(ExtensionRequest $extension, User $actor, string $decision, ?string $comment = null): ExceptionRequest
    {
        $exception = $extension->exceptionRequest;

        if ($extension->state !== ExtensionRequest::STATE_PENDING
            || $exception->state !== ExceptionRequest::STATE_EXTENSION_REQUESTED) {
            throw new WorkflowException(__('This extension request has already been decided.'));
        }
        if ($actor->id === $exception->requester_id || $actor->id === $extension->requested_by) {
            throw new WorkflowException(__('You cannot decide on your own extension request.'));
        }
        if ($extension->is_reapproval_required && ! $actor->hasRole(User::ROLE_SECURITY_REVIEWER, User::ROLE_TENANT_ADMIN)) {
            throw new WorkflowException(__('The extension limit was exceeded: a Security Reviewer must re-approve it.'));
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

            $this->notifier->extensionDecided($exception, $approve, $comment);

            return $exception->refresh();
        });
    }

    // -----------------------------------------------------------------------
    // Watchers, archive, periodic review
    // -----------------------------------------------------------------------

    /**
     * Watchers can view the exception and receive the requester's e-mails.
     */
    public function updateWatchers(ExceptionRequest $exception, User $actor, array $userIds): ExceptionRequest
    {
        $userIds = array_values(array_unique(array_diff($userIds, [$exception->requester_id])));
        $old     = $exception->watchers ?? [];

        $exception->update(['watchers' => $userIds]);

        AuditLog::record(
            tenantId:   $actor->tenant_id,
            entityType: 'exception_request',
            entityId:   $exception->id,
            action:     'watchers_updated',
            actorId:    $actor->id,
            oldValue:   ['watchers' => $old],
            newValue:   ['watchers' => $userIds],
        );

        return $exception->refresh();
    }

    public function archive(ExceptionRequest $exception, User $actor): ExceptionRequest
    {
        $this->assertTransition($exception, ExceptionRequest::STATE_ARCHIVED);

        return DB::transaction(function () use ($exception, $actor) {
            $oldState = $exception->state;
            $exception->update(['state' => ExceptionRequest::STATE_ARCHIVED, 'previous_state' => $oldState]);

            AuditLog::record(
                tenantId:   $actor->tenant_id,
                entityType: 'exception_request',
                entityId:   $exception->id,
                action:     'archived',
                actorId:    $actor->id,
                oldValue:   ['state' => $oldState],
                newValue:   ['state' => ExceptionRequest::STATE_ARCHIVED],
            );

            return $exception->refresh();
        });
    }

    /**
     * Security confirms that an active exception is still needed.
     */
    public function confirmPeriodicReview(ExceptionRequest $exception, User $actor, string $notes): ExceptionRequest
    {
        if (! in_array($exception->state, [ExceptionRequest::STATE_APPROVED, ExceptionRequest::STATE_EXPIRING_SOON], true)) {
            throw new WorkflowException(__('Only active exceptions can be reviewed.'));
        }
        if ($actor->id === $exception->requester_id) {
            throw new WorkflowException(__('The requester cannot review their own exception.'));
        }

        return DB::transaction(function () use ($exception, $actor, $notes) {
            $exception->update([
                'last_periodic_review_at'   => now(),
                'last_periodic_reviewer_id' => $actor->id,
            ]);

            AuditLog::record(
                tenantId:   $actor->tenant_id,
                entityType: 'exception_request',
                entityId:   $exception->id,
                action:     'periodic_review',
                actorId:    $actor->id,
                newValue:   ['outcome' => 'still_needed', 'reason' => $notes],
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
            throw new WorkflowException(__('This action is not allowed while the exception is ":state".', [
                'state' => __(ucfirst(str_replace('_', ' ', $exception->state))),
            ]));
        }
    }

    protected function assertActor(ExceptionRequest $exception, User $actor): void
    {
        // Only the requester (or a tenant admin) can submit a request
        if ($exception->requester_id !== $actor->id && ! $actor->isTenantAdmin()) {
            throw new WorkflowException(__('Access denied: you can only submit your own exception requests.'));
        }
    }
}
