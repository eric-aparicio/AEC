<?php

namespace App\Http\Controllers;

use App\Models\ApprovalStep;
use App\Models\AuditLog;
use App\Models\ExceptionRequest;
use App\Services\ApprovalEngine;
use App\Services\ExceptionRequestService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ApprovalController extends Controller
{
    public function __construct(
        protected ApprovalEngine          $engine,
        protected ExceptionRequestService $service,
    ) {}

    /**
     * GET /approvals - Pending approvals for the current user
     */
    public function index()
    {
        $user = Auth::user();

        $pendingSteps = ApprovalStep::with(['exceptionRequest.requester', 'exceptionRequest.riskAssessment'])
                                    ->where('approver_id', $user->id)
                                    ->where('state', ApprovalStep::STATE_PENDING)
                                    ->orderBy('created_at', 'asc')
                                    ->get();

        return inertia('Approvals/Index', [
            'pendingSteps' => $pendingSteps,
        ]);
    }

    /**
     * POST /approvals/{step}/decide
     * Body: { decision: 'approve'|'reject', comment: '...' }
     */
    public function decide(Request $request, ApprovalStep $step)
    {
        $data = $request->validate([
            'decision' => 'required|in:approve,reject',
            'comment'  => 'nullable|string|max:2000',
        ]);

        $user      = Auth::user();
        $exception = $step->exceptionRequest;

        // Security: ensure the step belongs to a request in the user's tenant
        abort_if($exception->tenant_id !== $user->tenant_id, 403);

        // Security: ensure user is the designated approver for this step
        if ($step->approver_id && $step->approver_id !== $user->id) {
            abort(403, 'You are not the designated approver for this step.');
        }

        $nextState = $this->engine->processDecision($step, $data['decision'], $user, $data['comment']);

        // Update exception state if it changed
        if ($nextState !== $exception->state) {
            $oldState = $exception->state;
            $updates  = ['state' => $nextState, 'previous_state' => $oldState];

            if ($nextState === ExceptionRequest::STATE_APPROVED) {
                $updates['approved_at'] = now();
            }

            $exception->update($updates);

            AuditLog::record(
                tenantId:   $user->tenant_id,
                entityType: 'exception_request',
                entityId:   $exception->id,
                action:     'approval_decision',
                actorId:    $user->id,
                oldValue:   ['state' => $oldState, 'step' => $step->step_order, 'decision' => 'pending'],
                newValue:   ['state' => $nextState, 'step' => $step->step_order, 'decision' => $data['decision']],
            );
        }

        return redirect()->route('exceptions.show', $exception->id)
                         ->with('success', 'Decision recorded successfully.');
    }

    /**
     * POST /approvals/{step}/delegate
     */
    public function delegate(Request $request, ApprovalStep $step)
    {
        $data = $request->validate([
            'delegate_to' => 'required|uuid',
            'comment'     => 'nullable|string',
        ]);

        $user = Auth::user();
        abort_if($step->exceptionRequest->tenant_id !== $user->tenant_id, 403);

        $delegatee = \App\Models\User::findOrFail($data['delegate_to']);

        $step->update([
            'state'        => ApprovalStep::STATE_DELEGATED,
            'delegated_to' => $delegatee->id,
            'decided_by'   => $user->id,
            'decided_at'   => now(),
            'comment'      => $data['comment'],
        ]);

        // Create a new step for the delegatee
        ApprovalStep::create([
            'exception_request_id' => $step->exception_request_id,
            'step_order'           => $step->step_order, // same order
            'approver_type'        => 'user',
            'approver_id'          => $delegatee->id,
            'state'                => ApprovalStep::STATE_PENDING,
            'timeout_hours'        => $step->timeout_hours,
            'escalate_to_id'       => $step->escalate_to_id,
        ]);

        AuditLog::record(
            tenantId:   $user->tenant_id,
            entityType: 'approval_step',
            entityId:   $step->id,
            action:     'delegated',
            actorId:    $user->id,
            newValue:   ['delegated_to' => $delegatee->id, 'delegatee_name' => $delegatee->name],
        );

        return back()->with('success', "Step delegated to {$delegatee->name}.");
    }
}
