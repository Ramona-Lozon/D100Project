<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Light limits per signed-in account, so a runaway script (or a stuck key) can't flood the server:
 * 60 changes a minute (rolls, attacks, edits, item mail) and 300 page loads a minute (the encounter page's
 * 2-second refresh is 30 a minute). Normal play never gets near either.
 */
class ThrottleGameActions
{
    public const WRITES_PER_MINUTE = 60;

    public const READS_PER_MINUTE = 300;

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return $next($request);
        }
        $write = ! $request->isMethodSafe();
        $key = ($write ? 'writes:' : 'reads:').$user->id;
        $max = $write ? self::WRITES_PER_MINUTE : self::READS_PER_MINUTE;
        if (RateLimiter::tooManyAttempts($key, $max)) {
            $wait = RateLimiter::availableIn($key);
            if ($write && $request->header('X-Inertia')) {
                return back()->with('error', "Slow down: too many actions in a minute. Try again in {$wait} seconds.");
            }

            return response('Too many requests. Try again in '.$wait.' seconds.', 429, ['Retry-After' => $wait]);
        }
        RateLimiter::hit($key, 60);

        return $next($request);
    }
}
