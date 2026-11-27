<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Queue\Middleware\RateLimited;

class QueuedPasswordReset extends ResetPassword implements ShouldQueue
{
    use Queueable;

    public int $tries = 20;

    public int $timeout = 30;

    public array $backoff = [2, 5, 10, 30];

    public function __construct(string $token)
    {
        parent::__construct($token);
        $this->afterCommit();
    }

    public function middleware(): array
    {
        return [new RateLimited('mailtrap')];
    }

    public function toMail($notifiable): MailMessage
    {
        $expiresIn = config('auth.passwords.'.config('auth.defaults.passwords').'.expire');

        return (new MailMessage)
            ->subject('Reset Password CoFund')
            ->line('Permintaan reset password untuk akun CoFund kamu sudah diterima.')
            ->line('Gunakan token berikut di request POST /api/reset-password pada Postman:')
            ->line($this->token)
            ->line('Email akun: '.$notifiable->getEmailForPasswordReset())
            ->line('Token berlaku selama '.$expiresIn.' menit. Jika kamu tidak meminta reset password, abaikan email ini.');
    }
}
