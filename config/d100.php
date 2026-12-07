<?php

/*
 * Security settings for the D100 game manager. Set the env values in the server's .env.
 */
return [
    // The very first account (the Overseer) can only be created with this code. Leave it empty to
    // make first-time setup impossible from the website (then use: php artisan d100:overseer).
    'setup_code' => env('D100_SETUP_CODE'),

    // Overseer accounts must turn on two-factor authentication before using the app.
    'require_overseer_2fa' => (bool) env('D100_REQUIRE_OVERSEER_2FA', true),

    // Hidden honeypot field + minimum time to fill in login / register / password forms.
    'bot_guard' => (bool) env('D100_BOT_GUARD', true),
    'bot_guard_min_seconds' => 2,

    // Invite links stop working after this many days.
    'invite_days' => (int) env('D100_INVITE_DAYS', 7),

    // Strict browser headers (Content-Security-Policy and HSTS). Only sent when APP_ENV=production,
    // so `php artisan serve` + Vite on your network keep working. HSTS is also only sent over HTTPS.
    // Set D100_CSP_REPORT_ONLY=true to test the policy: the browser logs problems instead of blocking.
    'csp' => (bool) env('D100_CSP', true),
    'csp_report_only' => (bool) env('D100_CSP_REPORT_ONLY', false),
    'hsts' => (bool) env('D100_HSTS', true),
];
