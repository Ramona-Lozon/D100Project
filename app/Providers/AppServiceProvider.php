<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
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
        // Passwords: at least 12 characters, and not one found in a known data breach
        // (checked against haveibeenpwned.com without sending the password: only 5 characters of its hash).
        Password::defaults(fn () => Password::min(12)->uncompromised());

        // Rate limits for the account forms. Errors go back to the form instead of a bare 429 page.
        $tooMany = fn (string $field) => fn (Request $request, array $headers) => back()
            ->withErrors([$field => 'Too many attempts. Try again in '.($headers['Retry-After'] ?? 60).' seconds.'])
            ->withInput($request->except('password', 'password_confirmation'));
        RateLimiter::for('register', fn (Request $r) => Limit::perHour(5)->by('register|'.$r->ip())->response($tooMany('email')));
        RateLimiter::for('password-email', fn (Request $r) => [
            Limit::perMinutes(15, 3)->by('reset-email|'.Str::lower((string) $r->input('email')).'|'.$r->ip())->response($tooMany('email')),
            Limit::perHour(10)->by('reset-ip|'.$r->ip())->response($tooMany('email')),
        ]);
        RateLimiter::for('password-reset', fn (Request $r) => Limit::perMinutes(15, 5)->by('reset|'.$r->ip())->response($tooMany('password')));
        RateLimiter::for('two-factor', fn (Request $r) => Limit::perMinute(5)->by('2fa|'.$r->session()->getId().'|'.$r->ip())->response($tooMany('code')));
    }
}
