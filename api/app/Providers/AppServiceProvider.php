<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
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
