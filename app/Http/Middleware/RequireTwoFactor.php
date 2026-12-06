<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Overseers without two-factor turned on can only reach the page that turns it on (and log out). */
class RequireTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user?->needsTwoFactor() && ! $request->routeIs('account.security*', 'logout')) {
            return redirect()->route('account.security')->with('error', 'Overseer accounts need two-factor authentication. Set it up to continue.');
        }

        return $next($request);
    }
}
