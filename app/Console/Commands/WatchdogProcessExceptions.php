<?php

namespace App\Console\Commands;

use App\Models\ApprovalStep;
use App\Models\AuditLog;
use App\Models\ExceptionRequest;
use App\Models\ExtensionRequest;
use App\Models\User;
use App\Services\ApprovalEngine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class WatchdogProcessExceptions extends Command
{
    protected $signature = 'aec:watchdog';

    protected $description = 'Process approval step timeouts (escalation) and exception expirations';

    public function handle(ApprovalEngine $engine): int
    {
        $this->info('Starting AEC Watchdog...');

        $this->processStepTimeouts($engine);
        $this->processExpirations();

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
            ->map(fn ($group) => $group->first()); // current step per exception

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
                    ]);

                    AuditLog::record(
                        tenantId:   $exception->tenant_id,
                        entityType: 'exception_request',
                        entityId:   $exception->id,
                        action:     'escalated',
                        actorId:    null, // system
                        newValue:   ['step' => $step->step_order, 'escalated_to' => $escalateTo, 'reason' => 'Approval step timed out'],
                    );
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
            ->orderBy('created_at')
            ->value('id');

        return $target && $target !== $exception->requester_id ? $target : null;
    }

    protected function processExpirations(): void
    {
        $today = today();

        // Access is valid through date_end (inclusive). Within 7 days: expiring_soon.
        $expiringCount = ExceptionRequest::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('state', ExceptionRequest::STATE_APPROVED)
            ->whereDate('date_end', '>=', $today)
            ->whereDate('date_end', '<=', $today->copy()->addDays(7))
            ->update(['state' => ExceptionRequest::STATE_EXPIRING_SOON, 'previous_state' => ExceptionRequest::STATE_APPROVED, 'updated_at' => now()]);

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
            });
            $expiredCount++;
        }

        $this->info("Marked {$expiringCount} exceptions as expiring soon.");
        $this->info("Processed {$expiredCount} expired exceptions.");
    }
}
