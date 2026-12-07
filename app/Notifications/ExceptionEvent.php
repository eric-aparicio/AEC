<?php

namespace App\Notifications;

use App\Models\ExceptionRequest;
use App\Models\NotificationLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Generic e-mail about something that happened to an exception request.
 *
 * Queued: run `php artisan queue:work` (or the Docker "worker" service).
 * Delivery status is tracked in notification_logs (queued → sent | failed).
 */
class ExceptionEvent extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** notification_logs row tracking this delivery */
    public ?string $logId = null;

    public function backoff(): array
    {
        return [60, 300];
    }

    public function __construct(
        public ExceptionRequest $exception,
        public string $eventType,
        public string $subjectLine,
        public array $lines,
        public string $actionText = 'Open exception',
    ) {}

    /** Called by the queue once all retries are exhausted */
    public function failed(\Throwable $e): void
    {
        if ($this->logId) {
            NotificationLog::allTenants()->whereKey($this->logId)->update([
                'status'        => 'failed',
                'error_message' => mb_substr($e->getMessage(), 0, 1000),
            ]);
        }
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // Rendered in the recipient's language (User::preferredLocale())
        $mail = (new MailMessage)
            ->subject("[{$this->exception->human_readable_id}] " . __($this->subjectLine))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name]))
            ->salutation(__('Regards,') . "\n" . config('app.name'));

        foreach ($this->lines as $line) {
            // A line is a translation key, or [key, params]
            $mail->line(is_array($line) ? __($line[0], $line[1] ?? []) : __($line));
        }

        return $mail
            ->line(__('**:title** · risk :level', [
                'title' => $this->exception->title,
                'level' => mb_strtoupper(__(ucfirst((string) $this->exception->criticality))),
            ]))
            ->action(__($this->actionText), route('exceptions.show', $this->exception->id));
    }
}
