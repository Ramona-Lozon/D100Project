<?php

namespace App\Security;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;

/**
 * Bot checks for the login, register and password forms:
 * - a honeypot: a field people never see (hidden with CSS, skipped by keyboards and screen readers) that
 *   form-filling bots fill in;
 * - a time trap: the page hands out a signed timestamp, and a form sent back faster than a person could
 *   type it (or hours later, replayed) is refused;
 * - Cloudflare Turnstile, when keys are set.
 */
class BotGuard
{
    public const HONEYPOT = 'website';

    public const STARTED = 'form_started';

    public const TURNSTILE = 'cf-turnstile-response';

    public function __construct(private Turnstile $turnstile) {}

    /** For the page: the signed timestamp and the Turnstile site key. */
    public function props(): array
    {
        return [
            'started' => Crypt::encryptString((string) time()),
            'turnstile' => $this->turnstile->siteKey(),
            'enabled' => (bool) config('d100.bot_guard'),
        ];
    }

    public function check(Request $request): void
    {
        if (config('d100.bot_guard')) {
            if (filled($request->input(self::HONEYPOT))) {
                throw ValidationException::withMessages(['form' => 'Something went wrong. Reload the page and try again.']);
            }
            try {
                $started = (int) Crypt::decryptString((string) $request->input(self::STARTED));
            } catch (DecryptException) {
                $started = 0;
            }
            $age = time() - $started;
            if ($age < config('d100.bot_guard_min_seconds') || $age > 3 * 3600) {
                throw ValidationException::withMessages(['form' => 'That was a bit quick (or the page is old). Reload the page and try again.']);
            }
        }
        if (! $this->turnstile->passes($request->input(self::TURNSTILE), $request->ip())) {
            throw ValidationException::withMessages(['form' => 'Please complete the "I am human" check.']);
        }
    }
}
