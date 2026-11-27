<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class CoFundEventEmail extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly string $subjectLine,
        private readonly array $messageLines,
    ) {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject($this->subjectLine);

        foreach ($this->messageLines as $line) {
            $mail->line($line);
        }

        return $mail;
    }
}
