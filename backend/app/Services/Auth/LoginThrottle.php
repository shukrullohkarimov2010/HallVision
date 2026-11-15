<?php

namespace App\Services\Auth;

use App\Exceptions\ApiException;
use Illuminate\Support\Facades\RateLimiter;

/** Lockout after 5 failed attempts per 15 minutes for an IP + login pair (docs/03 section 4). */
class LoginThrottle
{
    public const MAX_ATTEMPTS = 5;

    public const DECAY_SECONDS = 900;

    public function key(string $scope, string $ip, string $login): string
    {
        return $scope.':'.sha1(mb_strtolower($login).'|'.$ip);
    }

    public function ensureNotLocked(string $key): void
    {
        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            throw ApiException::rateLimited(RateLimiter::availableIn($key));
        }
    }

    public function hitFailure(string $key): void
    {
        RateLimiter::hit($key, self::DECAY_SECONDS);
    }

    public function clear(string $key): void
    {
        RateLimiter::clear($key);
    }
}
