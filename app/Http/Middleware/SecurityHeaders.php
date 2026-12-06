<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Browser security headers.
 *
 * Always sent (safe in dev, over http and on your LAN):
 *   - X-Frame-Options / frame-ancestors: the site can't be put inside another site's frame (clickjacking).
 *   - X-Content-Type-Options: the browser trusts our content types instead of guessing.
 *   - Referrer-Policy: other sites only see our domain, never page paths.
 *   - Permissions-Policy: camera, microphone, location etc. are switched off.
 *
 * Production only (APP_ENV=production, and no Vite dev server running):
 *   - Content-Security-Policy: scripts, styles and frames may only come from this site and from
 *     Cloudflare Turnstile. Injected <script> from anywhere else is blocked.
 *   - Strict-Transport-Security (HTTPS only): the browser refuses plain http for this domain for a year.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;

        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()');
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');

        if (! $this->strict()) {
            return $response;
        }

        if (config('d100.csp')) {
            $name = config('d100.csp_report_only') ? 'Content-Security-Policy-Report-Only' : 'Content-Security-Policy';
            $headers->set($name, $this->policy($request));
        }

        if (config('d100.hsts') && $request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }

    /** Strict headers only in production, and never while `npm run dev` is serving assets. */
    protected function strict(): bool
    {
        return app()->isProduction() && ! Vite::isRunningHot();
    }

    protected function policy(Request $request): string
    {
        $turnstile = 'https://challenges.cloudflare.com';

        $rules = [
            "default-src 'self'",
            "script-src 'self' {$turnstile}",
            // Vue sets some inline styles (bar widths, transitions); styles can't run code.
            "style-src 'self' 'unsafe-inline'",
            // data: is the two-factor QR code.
            "img-src 'self' data: blob:",
            "font-src 'self' data:",
            "connect-src 'self' {$turnstile}",
            "frame-src {$turnstile}",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
        ];

        if ($request->isSecure()) {
            $rules[] = 'upgrade-insecure-requests';
        }

        return implode('; ', $rules);
    }
}
