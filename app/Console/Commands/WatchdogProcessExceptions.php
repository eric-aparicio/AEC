<?php

namespace App\Console\Commands;

use App\Models\ApprovalStep;
use App\Models\AuditLog;
use App\Models\ExceptionRequest;
use App\Models\ExtensionRequest;
use App\Models\User;
use App\Services\ApprovalEngine;
use App\Services\Notifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class WatchdogProcessExceptions extends Command
{
    protected $signature = 'aec:watchdog';

    protected $description = 'Process approval step timeouts (escalation), exception expirations and break-glass review SLAs';

    protected Notifier $notifier;

    public function handle(ApprovalEngine $engine, Notifier $notifier): int
    {
        $this->notifier = $notifier;
        $this->info('Starting AEC Watchdog...');

        $this->processStepTimeouts($engine);
        $this->processExpirations();
        $this->processBreakGlassReviews();
        $this->processPeriodicReviews();

        $this->info('Watchdog execution completed.');

        return self::SUCCESS;
    }

    /**
     * Only the current step (lowest pending) of an exception awaiting approval
     * is on the clock. Its timer starts when the previous step was decided
     * (or when the step was created for the first step / escalations).
     */
    protected function processStepTimeouts(ApprovalEngine $engine): void
    {
        $count = 0;

        $steps = ApprovalStep::where('state', ApprovalStep::STATE_PENDING)
            ->whereHas('exceptionRequest', fn ($q) => $q
                ->withoutGlobalScopes()
                ->where('state', ExceptionRequest::STATE_AWAITING_APPROVAL))
            ->orderBy('step_order')
            ->get()
            ->groupBy('exception_request_id')
            // current step per exception (several rows when it is a quorum)
            ->flatMap(fn ($group) => $group->where('step_order', $group->min('step_order')));

        foreach ($steps as $step) {
            if (! $step->timeout_hours) continue;

            $previousDecision = ApprovalStep::where('exception_request_id', $step->exception_request_id)
                ->where('step_order', '<', $step->step_order)
                ->max('decided_at');

            $startedAt = $previousDecision && $step->created_at->lt($previousDecision)
                ? \Carbon\Carbon::parse($previousDecision)
                : $step->created_at;

            if (now()->lt($startedAt->copy()->addHours($step->timeout_hours))) {
                continue;
            }

            DB::transaction(function () use ($step, $engine) {
                /** @var ExceptionRequest $exception */
                $exception = ExceptionRequest::withoutGlobalScopes()->findOrFail($step->exception_request_id);

                $step->update([
                    'state'   => ApprovalStep::STATE_EXPIRED,
                    'comment' => 'Step timed out automatically by watchdog.',
                ]);

                $escalateTo = $this->resolveEscalationTarget($step, $exception);

                if ($escalateTo) {
                    ApprovalStep::create([
                        'exception_request_id' => $exception->id,
                        'step_order'           => $step->step_order,
                        'approver_type'        => 'escalation',
                        'approver_id'          => $escalateTo,
                        'state'                => ApprovalStep::STATE_PENDING,
                        'timeout_hours'        => $step->timeout_hours,
                        'escalated_at'         => now(),
                        'is_quorum'            => $step->is_quorum,
                        'quorum_required_count'=> $step->quorum_required_count,
                    ]);

                    AuditLog::record(
                        tenantId:   $exception->tenant_id,
                        entityType: 'exception_request',
                        entityId:   $exception->id,
                        action:     'escalated',
                        actorId:    null, // system
                        newValue:   ['step' => $step->step_order, 'escalated_to' => $escalateTo, 'reason' => 'Approval step timed out'],
                    );

                    $target = User::withoutGlobalScopes()->find($escalateTo);
                    if ($target) {
                        $this->notifier->stepAssigned($exception, $target, 'An approval step timed out and was escalated to you.');
                    }
                    return;
                }

                // No escalation path left: deny the request
                $oldState = $exception->state;
                $exception->update(['state' => ExceptionRequest::STATE_REJECTED, 'previous_state' => $oldState]);
                $engine->skipPendingSteps($exception, 'Skipped: request rejected after approval timeout.');

                AuditLog::record(
                    tenantId:   $exception->tenant_id,
                    entityType: 'exception_request',
                    entityId:   $exception->id,
                    action:     'state_transition',
                    actorId:    null, // system
                    oldValue:   ['state' => $oldState],
                    newValue:   ['state' => ExceptionRequest::STATE_REJECTED, 'reason' => 'Approval timed out with no escalation path'],
                );

                $this->notifier->decided($exception, 'rejected', 'No decision was taken in time.');
            });

            $count++;
        }

        $this->info("Processed {$count} step timeouts.");
    }

    /**
     * Escalate once: to the configured target, otherwise to a tenant admin.
     * An escalation step that times out is not escalated again.
     */
    protected function resolveEscalationTarget(ApprovalStep $step, ExceptionRequest $exception): ?string
    {
        if ($step->approver_type === 'escalation') {
            return null;
        }

        $target = $step->escalate_to_id ?: User::withoutGlobalScopes()
            ->where('tenant_id', $exception->tenant_id)
            ->where('role', User::ROLE_TENANT_ADMIN)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->whereNotIn('id', array_filter([$exception->requester_id, $step->approver_id]))
            // nobody already sitting in this step (quorum seats)
            ->whereNotIn('id', ApprovalStep::where('exception_request_id', $exception->id)
                ->where('step_order', $step->step_order)
                ->whereIn('state', [ApprovalStep::STATE_PENDING, ApprovalStep::STATE_APPROVED])
                ->whereNotNull('approver_id')
                ->pluck('approver_id')->all())
            ->orderBy('created_at')
            ->value('id');

        return $target && $target !== $exception->requester_id ? $target : null;
    }

    protected function processExpirations(): void
    {
        $today = today();

        // Access is valid through date_end (inclusive). Within 7 days: expiring_soon.
        $expiring = ExceptionRequest::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('state', ExceptionRequest::STATE_APPROVED)
            ->whereDate('date_end', '>=', $today)
            ->whereDate('date_end', '<=', $today->copy()->addDays(7))
            ->get();

        foreach ($expiring as $exception) {
            DB::transaction(function () use ($exception) {
                $exception->update(['state' => ExceptionRequest::STATE_EXPIRING_SOON, 'previous_state' => ExceptionRequest::STATE_APPROVED]);

                AuditLog::record(
                    tenantId:   $exception->tenant_id,
                    entityType: 'exception_request',
                    entityId:   $exception->id,
                    action:     'state_transition',
                    actorId:    null, // system
                    oldValue:   ['state' => ExceptionRequest::STATE_APPROVED],
                    newValue:   ['state' => ExceptionRequest::STATE_EXPIRING_SOON, 'reason' => 'Ends within 7 days'],
                );

                $this->notifier->expiringSoon($exception);
            });
        }
        $expiringCount = $expiring->count();

        $expiredExceptions = ExceptionRequest::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('state', [
                ExceptionRequest::STATE_APPROVED,
                ExceptionRequest::STATE_EXPIRING_SOON,
                ExceptionRequest::STATE_EXTENSION_REQUESTED,
            ])
            ->whereDate('date_end', '<', $today)
            ->get();

        $expiredCount = 0;
        foreach ($expiredExceptions as $exception) {
            DB::transaction(function () use ($exception) {
                // A pending extension that was not decided in time lapses
                $exception->extensionRequests()
                    ->where('state', ExtensionRequest::STATE_PENDING)
                    ->update(['state' => ExtensionRequest::STATE_REJECTED, 'reviewed_at' => now()]);

                // High/Critical need closure evidence: pending_closure. Others close automatically.
                $nextState = $exception->requiresCompensatingControls()
                    ? ExceptionRequest::STATE_PENDING_CLOSURE
                    : ExceptionRequest::STATE_CLOSED;

                $oldState = $exception->state;
                $exception->update(array_filter([
                    'state'          => $nextState,
                    'previous_state' => $oldState,
                    'expired_at'     => now(),
                    'closed_at'      => $nextState === ExceptionRequest::STATE_CLOSED ? now() : null,
                ]));

                AuditLog::record(
                    tenantId:   $exception->tenant_id,
                    entityType: 'exception_request',
                    entityId:   $exception->id,
                    action:     'state_transition',
                    actorId:    null, // system
                    oldValue:   ['state' => $oldState],
                    newValue:   ['state' => $nextState, 'reason' => 'Exception expired'],
                );

                $this->notifier->expired($exception);
            });
            $expiredCount++;
        }

        $this->info("Marked {$expiringCount} exceptions as expiring soon.");
        $this->info("Processed {$expiredCount} expired exceptions.");
    }

    /**
     * Break-glass access must be reviewed by security within 24h of activation.
     * When the SLA is missed the breach is recorded once in the audit trail and
     * security reviewers + tenant admins are alerted. Access is not revoked
     * automatically: cutting emergency access mid-incident is a security call.
     */
    protected function processBreakGlassReviews(): void
    {
        $overdue = ExceptionRequest::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('is_break_glass', true)
            ->whereNull('break_glass_reviewed_at')
            ->whereNotNull('approved_at')
            ->where('approved_at', '<=', now()->subHours(24))
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                  ->from('audit_logs')
                  ->whereColumn('audit_logs.entity_id', 'exception_requests.id')
                  ->where('audit_logs.action', 'break_glass_review_overdue');
            })
            ->get();

        foreach ($overdue as $exception) {
            DB::transaction(function () use ($exception) {
                AuditLog::record(
                    tenantId:   $exception->tenant_id,
                    entityType: 'exception_request',
                    entityId:   $exception->id,
                    action:     'break_glass_review_overdue',
                    actorId:    null, // system
                    newValue:   ['activated_at' => $exception->approved_at->toISOString(), 'reason' => 'Post-hoc review not done within 24h'],
                );

                $this->notifier->breakGlassOverdue($exception);
            });
        }

        $this->info("Flagged {$overdue->count()} overdue break-glass reviews.");
    }

    /**
     * Active exceptions must be re-confirmed by security every
     * tenant.periodic_review_days. Flag (audit + e-mail) once per cycle.
     */
    protected function processPeriodicReviews(): void
    {
        $count = 0;

        $active = ExceptionRequest::withoutGlobalScopes()
            ->whereNull('exception_requests.deleted_at')
            ->whereIn('state', [ExceptionRequest::STATE_APPROVED, ExceptionRequest::STATE_EXPIRING_SOON])
            ->with('tenant')
            ->get();

        foreach ($active as $exception) {
            if (! $exception->isPeriodicReviewDue($exception->tenant?->periodic_review_days)) {
                continue;
            }

            $cycleStart = $exception->last_periodic_review_at ?? $exception->approved_at;
            $alreadyFlagged = AuditLog::withoutGlobalScopes()
                ->where('entity_id', $exception->id)
                ->where('action', 'periodic_review_due')
                ->where('created_at', '>=', $cycleStart)
                ->exists();
            if ($alreadyFlagged) {
                continue;
            }

            DB::transaction(function () use ($exception) {
                AuditLog::record(
                    tenantId:   $exception->tenant_id,
                    entityType: 'exception_request',
                    entityId:   $exception->id,
                    action:     'periodic_review_due',
                    actorId:    null, // system
                    newValue:   ['period_days' => $exception->tenant->periodic_review_days, 'reason' => 'Periodic review due'],
                );

                $this->notifier->periodicReviewDue($exception);
            });
            $count++;
        }

        $this->info("Flagged {$count} periodic reviews as due.");
    }
}
