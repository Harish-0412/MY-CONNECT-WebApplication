<?php

namespace App\Providers;

use App\Mail\BrevoTransport;
use App\Telephony\TelephonyManager;
use App\Telephony\TelephonyProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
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
        $this->app->bind(TelephonyProvider::class, fn ($app) => $app->make(TelephonyManager::class)->active());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Mail::extend('brevo', fn (array $config = []) => new BrevoTransport(
            (string) ($config['key'] ?? ''),
            (string) ($config['endpoint'] ?? 'https://api.brevo.com/v3/smtp/email'),
        ));

        RateLimiter::for('identity', function (Request $request): array {
            $attempts = max(1, config('identity.attempts_per_minute'));
            $email = $request->input('email');
            $subject = is_string($email) ? strtolower($email) : ($request->hasSession()
                ? ($request->session()->get('identity.challenge.user') ?? $request->user()?->id)
                : null);
            $limits = [Limit::perMinute($attempts * 5)->by('identity-ip:'.$request->ip())];
            if ($subject !== null) {
                $limits[] = Limit::perMinute($attempts)->by('identity-subject:'.hash('sha256', (string) $subject));
            }

            return $limits;
        });
    }
}
