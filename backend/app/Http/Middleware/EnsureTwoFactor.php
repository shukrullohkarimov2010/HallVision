<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Support\TwoFactorPolicy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** `2fa`: owners and super admins past the grace period must confirm 2FA before using the API (docs/01 section 8). */
class EnsureTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user !== null && TwoFactorPolicy::blocks($user)) {
            throw ApiException::twoFactorRequired();
        }

        return $next($request);
    }
}
