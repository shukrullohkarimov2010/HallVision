<?php

namespace App\Http\Middleware;

use App\Support\Iso;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds `X-Server-Time` (UTC ISO, ms) to every /api/edge/* response, errors included, for clock-skew estimation.
 * Registered first in the `api` group so it also wraps authentication and throttling failures.
 */
class EdgeServerTime
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! $request->is('api/edge/*')) {
            return $response;
        }
        $response->headers->set('X-Server-Time', (string) Iso::millis(now()));

        return $response;
    }
}
