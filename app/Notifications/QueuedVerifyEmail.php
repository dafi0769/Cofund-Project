<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Middleware\RateLimited;

class QueuedVerifyEmail extends VerifyEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 20;

    public int $timeout = 30;

    public array $backoff = [2, 5, 10, 30];

    public function __construct()
    {
        $this->afterCommit();
    }

    public function middleware(): array
    {
        return [new RateLimited('mailtrap')];
    }
}
