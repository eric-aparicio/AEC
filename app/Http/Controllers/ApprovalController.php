<?php

namespace App\Http\Controllers;

use App\Models\ApprovalStep;
use App\Models\User;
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
     * GET /approvals - Steps the current user can decide right now
     */
    public function index()
    {
        /** @var User $user */
        $user = Auth::user();

        $pendingSteps = $this->engine->actionableStepsQuery($user)
            ->with(['exceptionRequest.requester', 'exceptionRequest.riskAssessment'])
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
            'comment'  => 'nullable|string|max:2000|required_if:decision,reject',
        ]);

        /** @var User $user */
        $user = Auth::user();
        $this->authorizeStep($user, $step);

        $exception = $this->service->decide($step, $user, $data['decision'], $data['comment'] ?? null);

        return redirect()->route('exceptions.show', $exception->id)
                         ->with('success', __('Decision recorded successfully.'));
    }

    /**
     * POST /approvals/{step}/delegate
     * Body: { delegate_to: uuid } or { delegate_to_email: string }
     */
    public function delegate(Request $request, ApprovalStep $step)
    {
        $data = $request->validate([
            'delegate_to'       => 'nullable|uuid|required_without:delegate_to_email',
            'delegate_to_email' => 'nullable|email|required_without:delegate_to',
            'comment'           => 'nullable|string|max:2000',
        ]);

        /** @var User $user */
        $user = Auth::user();
        $this->authorizeStep($user, $step);

        // User queries are tenant-scoped by the global TenantScope
        $delegatee = ! empty($data['delegate_to'])
            ? User::find($data['delegate_to'])
            : User::where('email', $data['delegate_to_email'])->first();

        if (! $delegatee) {
            return back()->withErrors(['delegate_to' => __('User not found in your organization.')]);
        }

        $this->service->delegate($step, $user, $delegatee, $data['comment'] ?? null);

        return back()->with('success', __('Step delegated to :name.', ['name' => $delegatee->name]));
    }

    protected function authorizeStep(User $user, ApprovalStep $step): void
    {
        // Steps are not tenant-scoped themselves: go through the exception
        abort_if($step->exceptionRequest()->doesntExist(), 404);

        if ($step->exceptionRequest->requester_id === $user->id) {
            abort(403, 'Self-approval is prohibited.');
        }

        if ($step->state !== ApprovalStep::STATE_PENDING) {
            throw new \App\Exceptions\WorkflowException(__('This approval step has already been decided.'));
        }

        abort_unless(
            $this->engine->canDecide($user, $step),
            403,
            'You are not the designated approver for this step, or it is not its turn yet.'
        );
    }
}
