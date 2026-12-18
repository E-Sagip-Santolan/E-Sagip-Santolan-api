<?php

namespace App\Providers;

use App\Mail\Transport\BrevoTransport;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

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
        // Default password rule across registration, admin creation, and CLI setup.
        Password::defaults(fn () => Password::min(8)->letters()->numbers());

        // Limit login attempts to 5 per minute per email + IP.
        RateLimiter::for('login', function (Request $request) {
            $email = strtolower((string) $request->input('email', ''));

            return Limit::perMinute(5)->by($email.'|'.$request->ip());
        });

        // Limit volunteer registrations to 5 per minute per IP.
        RateLimiter::for('register', function (Request $request) {
            return Limit::perMinute(5)->by((string) $request->ip());
        });

        // Limit email availability checks to 10 per minute per IP to deter account enumeration.
        RateLimiter::for('check-email', function (Request $request) {
            return Limit::perMinute(10)->by((string) $request->ip());
        });

        // General API rate limit for authenticated requests.
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Limit E-Sagip Guide questions per volunteer per minute.
        RateLimiter::for('guide', function (Request $request) {
            $perMinute = max(1, (int) config('guide.limits.user_per_minute', 5));

            return Limit::perMinute($perMinute)
                ->by((string) ($request->user()?->id ?: $request->ip()));
        });

        // Limit sending 6-digit email verification codes to 3 per minute per user/IP.
        RateLimiter::for('email-verification-send', function (Request $request) {
            return Limit::perMinute(3)->by((string) ($request->user()?->id ?: $request->ip()));
        });

        // Limit checking 6-digit email verification codes to 5 per minute per user/IP.
        RateLimiter::for('email-verification-verify', function (Request $request) {
            return Limit::perMinute(5)->by((string) ($request->user()?->id ?: $request->ip()));
        });

        // Limit forgot-password OTP requests to 3 per minute per email + IP.
        RateLimiter::for('forgot-password', function (Request $request) {
            $email = strtolower(trim((string) $request->input('email', '')));

            return Limit::perMinute(3)->by($email.'|'.$request->ip());
        });

        // Limit password reset OTP attempts to 5 per minute per email + IP.
        RateLimiter::for('reset-password', function (Request $request) {
            $email = strtolower(trim((string) $request->input('email', '')));

            return Limit::perMinute(5)->by($email.'|'.$request->ip());
        });

        // Limit internal cron trigger calls to 5 per minute per IP.
        RateLimiter::for('internal-cron', function (Request $request) {
            return Limit::perMinute(5)->by((string) $request->ip());
        });

        Mail::extend('brevo', function () {
            return new BrevoTransport((string) config('services.brevo.api_key', ''));
        });
    }
}
