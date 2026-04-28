<?php

namespace App\Console\Commands;

use App\Models\ApprovalStep;
use App\Models\ExceptionRequest;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class WatchdogProcessExceptions extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'aec:watchdog';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Process expiring exceptions and step timeouts';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('Starting AEC Watchdog...');

        // 1. Process Approval Step timeouts
        $this->processStepTimeouts();

        // 2. Process Exception Expirations (Transition to expiring_soon or expired)
        $this->processExpirations();

        $this->info('Watchdog execution completed.');
    }

    protected function processStepTimeouts()
    {
        $pendingSteps = ApprovalStep::where('state', ApprovalStep::STATE_PENDING)->get();
        $count = 0;

        foreach ($pendingSteps as $step) {
            if (!$step->timeout_hours) continue;

            $deadline = Carbon::parse($step->created_at)->addHours($step->timeout_hours);
            
            if (now()->isAfter($deadline)) {
                DB::transaction(function () use ($step) {
                    $step->update([
                        'state'   => ApprovalStep::STATE_EXPIRED,
                        'comment' => 'Step timed out automatically by watchdog.',
                    ]);

                    // Escalate or transition exception state
                    $exception = $step->exceptionRequest;
                    if ($step->escalate_to_id) {
                        // Create escalation step
                        ApprovalStep::create([
                            'exception_request_id' => $exception->id,
                            'step_order'           => $step->step_order,
                            'approver_type'        => 'user',
                            'approver_id'          => $step->escalate_to_id,
                            'state'                => ApprovalStep::STATE_PENDING,
                        ]);
                    } else {
                        // Deny request if no escalation path
                        $exception->update(['state' => ExceptionRequest::STATE_REJECTED]);
                        
                        \App\Models\AuditLog::record(
                            tenantId:   $exception->tenant_id,
                            entityType: 'exception_request',
                            entityId:   $exception->id,
                            action:     'state_transition',
                            actorId:    null, // system
                            newValue:   ['state' => ExceptionRequest::STATE_REJECTED, 'reason' => 'timeout_no_escalation'],
                        );
                    }
                });
                $count++;
            }
        }
        
        $this->info("Processed {$count} step timeouts.");
    }

    protected function processExpirations()
    {
        // Transition to expiring_soon (<= 7 days)
        $expiringCount = ExceptionRequest::where('state', ExceptionRequest::STATE_APPROVED)
            ->where('date_end', '<=', now()->addDays(7))
            ->where('date_end', '>', now())
            ->update(['state' => ExceptionRequest::STATE_EXPIRING_SOON]);

        // Transition to expired or pending_closure
        $expiredExceptions = ExceptionRequest::whereIn('state', [
            ExceptionRequest::STATE_APPROVED,
            ExceptionRequest::STATE_EXPIRING_SOON
        ])->where('date_end', '<=', now())->get();

        $expiredCount = 0;
        foreach ($expiredExceptions as $exception) {
            DB::transaction(function () use ($exception) {
                // If compensating controls were required, it goes to pending closure. Else it goes to closed.
                $nextState = $exception->requiresCompensatingControls() 
                    ? ExceptionRequest::STATE_PENDING_CLOSURE 
                    : ExceptionRequest::STATE_CLOSED;
                
                $exception->update(['state' => $nextState]);

                \App\Models\AuditLog::record(
                    tenantId:   $exception->tenant_id,
                    entityType: 'exception_request',
                    entityId:   $exception->id,
                    action:     'state_transition',
                    actorId:    null, // system
                    newValue:   ['state' => $nextState, 'reason' => 'expiration'],
                );
            });
            $expiredCount++;
        }

        $this->info("Marked {$expiringCount} exceptions as expiring soon.");
        $this->info("Processed {$expiredCount} expired exceptions.");
    }
}
