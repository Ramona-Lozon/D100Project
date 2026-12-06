<?php

namespace App\Security;

use Illuminate\Support\Facades\Http;
use Throwable;

/** Cloudflare Turnstile: checks the token the widget put in the form. Switched off without keys. */
class Turnstile
{
    public const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    public function enabled(): bool
    {
        return filled(config('services.turnstile.site_key')) && filled(config('services.turnstile.secret_key'));
    }

    public function siteKey(): ?string
    {
        return $this->enabled() ? config('services.turnstile.site_key') : null;
    }

    public function passes(?string $token, ?string $ip): bool
    {
        if (! $this->enabled()) {
            return true;
        }
        if (! $token) {
            return false;
        }
        try {
            $response = Http::asForm()->timeout(8)->post(self::VERIFY_URL, [
                'secret' => config('services.turnstile.secret_key'),
                'response' => $token,
                'remoteip' => $ip,
            ]);

            return (bool) $response->json('success');
        } catch (Throwable) {
            return false; // Cloudflare unreachable: fail closed, the person can try again
        }
    }
}
