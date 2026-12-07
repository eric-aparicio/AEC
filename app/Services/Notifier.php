<?php

namespace App\Services;

use App\Models\ApprovalStep;
use App\Models\ExceptionRequest;
use App\Models\NotificationLog;
use App\Models\User;
use App\Notifications\ExceptionEvent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Sends lifecycle e-mails and records every attempt in notification_logs.
 * Delivery happens after the surrounding DB transaction commits, so a
 * rolled-back action never notifies anyone, and a mail failure never breaks
 * the business action.
 */
class Notifier
{
    // -----------------------------------------------------------------------
    // Events
    // -----------------------------------------------------------------------

    /** Approvers of the current stage (lowest pending step_order). */
    public function approvalPending(ExceptionRequest $exception): void
    {
        $order = $exception->approvalSteps()->where('state', ApprovalStep::STATE_PENDING)->min('step_order');
        if ($order === null) {
            return;
        }

        $steps = $exception->approvalSteps()
            ->where('state', ApprovalStep::STATE_PENDING)
            ->where('step_order', $order)
            ->get();

        $recipients = $steps->flatMap(fn (ApprovalStep $s) => $s->approver_id
            ? $this->users([$s->approver_id])
            : $this->usersWithRole($exception->tenant_id, [$s->group_id]));

        $this->send($exception, $recipients, 'approval_pending', 'Your approval is required', [
            [':name requested an access exception that is waiting for your decision.', ['name' => $exception->requester?->name]],
        ], 'Review and decide');
    }

    /** @param string|array $why translation key, or [key, params] */
    public function stepAssigned(ExceptionRequest $exception, User $approver, string|array $why): void
    {
        $this->send($exception, collect([$approver]), 'approval_pending', 'An approval step was assigned to you', [$why], 'Review and decide');
    }

    public function decided(ExceptionRequest $exception, string $outcome, ?string $comment): void
    {
        $lines = [$outcome === 'approved' ? 'Your exception request was **approved**.' : 'Your exception request was **rejected**.'];
        if ($comment) {
            $lines[] = ['Comment: :comment', ['comment' => $comment]];
        }
        $this->send($exception, $this->requesterAndWatchers($exception), "request_{$outcome}", $outcome === 'approved' ? 'Request approved' : 'Request rejected', $lines);
    }

    public function revoked(ExceptionRequest $exception, string $reason): void
    {
        $this->send($exception, $this->requesterAndWatchers($exception), 'revoked', 'Exception revoked', [
            'Your access exception has been revoked and must no longer be used.',
            ['Reason: :reason', ['reason' => $reason]],
        ]);
    }

    public function breakGlassActivated(ExceptionRequest $exception): void
    {
        $this->send($exception, $this->reviewers($exception), 'break_glass_activated', 'Break-glass access activated', [
            [':name activated emergency (break-glass) access.', ['name' => $exception->requester?->name]],
            'A post-hoc security review is required within 24 hours.',
        ], 'Review now');
    }

    public function breakGlassOverdue(ExceptionRequest $exception): void
    {
        $this->send($exception, $this->reviewers($exception), 'break_glass_overdue', 'OVERDUE: break-glass review', [
            'The mandatory 24h post-hoc review of this break-glass activation is overdue.',
        ], 'Review now');
    }

    public function periodicReviewDue(ExceptionRequest $exception): void
    {
        $this->send($exception, $this->reviewers($exception), 'periodic_review_due', 'Periodic review due', [
            'This active exception is due for its periodic review: confirm it is still needed or revoke it.',
        ], 'Review now');
    }

    public function extensionRequested(ExceptionRequest $exception, string $newEnd): void
    {
        $recipients = $this->usersWithRole($exception->tenant_id, [User::ROLE_MANAGER, User::ROLE_SECURITY_REVIEWER, User::ROLE_TENANT_ADMIN])
            ->reject(fn (User $u) => $u->id === $exception->requester_id);

        $this->send($exception, $recipients, 'extension_requested', 'Extension requested', [
            [':name asked to extend this exception until :date.', ['name' => $exception->requester?->name, 'date' => $newEnd]],
        ], 'Review the extension');
    }

    public function extensionDecided(ExceptionRequest $exception, bool $approved, ?string $comment): void
    {
        $lines = [$approved ? 'Your extension request was **approved**.' : 'Your extension request was **rejected**.'];
        if ($approved) {
            $lines[] = ['New end date: :date', ['date' => $exception->date_end->toDateString()]];
        }
        if ($comment) {
            $lines[] = ['Comment: :comment', ['comment' => $comment]];
        }
        $this->send($exception, $this->requesterAndWatchers($exception), $approved ? 'extension_approved' : 'extension_rejected', $approved ? 'Extension approved' : 'Extension rejected', $lines);
    }

    public function expiringSoon(ExceptionRequest $exception): void
    {
        $this->send($exception, $this->requesterAndWatchers($exception), 'expiring', 'Exception expiring soon', [
            ['Your access exception expires on :date.', ['date' => $exception->date_end->toDateString()]],
            'Request an extension if you still need it; otherwise the access will be removed.',
        ]);
    }

    public function expired(ExceptionRequest $exception): void
    {
        $lines = ['Your access exception has expired.'];
        if ($exception->state === ExceptionRequest::STATE_PENDING_CLOSURE) {
            $lines[] = 'Because of its risk level, you must close it with evidence that the access was removed.';
        }
        $this->send($exception, $this->requesterAndWatchers($exception), 'expired', 'Exception expired', $lines);
    }

    // -----------------------------------------------------------------------
    // Delivery
    // -----------------------------------------------------------------------

    protected function send(ExceptionRequest $exception, Collection $recipients, string $event, string $subject, array $lines, string $actionText = 'Open exception'): void
    {
        $recipients = $recipients->filter()->unique('id')->filter(fn (User $u) => $u->is_active);
        if ($recipients->isEmpty()) {
            return;
        }

        DB::afterCommit(function () use ($exception, $recipients, $event, $subject, $lines, $actionText) {
            foreach ($recipients as $user) {
                $log = NotificationLog::allTenants()->create([
                    'tenant_id'            => $exception->tenant_id,
                    'exception_request_id' => $exception->id,
                    'recipient_id'         => $user->id,
                    'channel'              => 'email',
                    'event_type'           => $event,
                    'subject'              => $subject,
                    'status'               => 'queued',
                ]);

                $notification = new ExceptionEvent($exception, $event, $subject, $lines, $actionText);
                $notification->logId = $log->id;

                try {
                    // Queued; marked "sent" by the NotificationSent listener
                    $user->notify($notification);
                } catch (\Throwable $e) {
                    // Queue backend unavailable, or a synchronous send failed
                    $log->update(['status' => 'failed', 'error_message' => mb_substr($e->getMessage(), 0, 1000)]);
                    Log::warning("AEC notification '{$event}' to {$user->email} failed: {$e->getMessage()}");
                }
            }
        });
    }

    protected function reviewers(ExceptionRequest $exception): Collection
    {
        return $this->usersWithRole($exception->tenant_id, [User::ROLE_SECURITY_REVIEWER, User::ROLE_TENANT_ADMIN])
            ->reject(fn (User $u) => $u->id === $exception->requester_id);
    }

    protected function requesterAndWatchers(ExceptionRequest $exception): Collection
    {
        return $this->users(array_merge([$exception->requester_id], $exception->watchers ?? []));
    }

    protected function users(array $ids): Collection
    {
        return User::allTenants()->whereIn('id', array_filter($ids))->get();
    }

    protected function usersWithRole(string $tenantId, array $roles): Collection
    {
        return User::allTenants()
            ->where('tenant_id', $tenantId)
            ->whereIn('role', array_filter($roles))
            ->where('is_active', true)
            ->get();
    }
}
