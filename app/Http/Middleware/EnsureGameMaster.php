<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureGameMaster
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->isGm(), 403, 'Only the game master can do that.');

        return $next($request);
    }
}
