<?php

namespace App\Providers;

use App\Mail\MailtrapSandboxTransport;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Mailtrap Sandbox API rate limits burst traffic; pace queued sends to ~1 every 10s.
        RateLimiter::for('mailtrap', fn () => (new Limit('', 1, 10))->by('cofund-mailtrap'));

        Mail::extend('mailtrap', function (array $config = []) {
            return new MailtrapSandboxTransport(
                $config['api_token'],
                (string) $config['inbox_id'],
            );
        });
    }
}
