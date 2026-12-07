<?php

namespace App\Notifications;

use App\Models\ExceptionRequest;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Generic e-mail about something that happened to an exception request.
 */
class ExceptionEvent extends Notification
{
    public function __construct(
        public ExceptionRequest $exception,
        public string $eventType,
        public string $subjectLine,
        public array $lines,
        public string $actionText = 'Open exception',
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject("[{$this->exception->human_readable_id}] {$this->subjectLine}")
            ->greeting("Hello {$notifiable->name},");

        foreach ($this->lines as $line) {
            $mail->line($line);
        }

        return $mail
            ->line("**{$this->exception->title}** · risk " . strtoupper((string) $this->exception->criticality))
            ->action($this->actionText, route('exceptions.show', $this->exception->id));
    }
}
