<?php

namespace App\Exceptions;

use Exception;

/** Domain error rendered as {"error": {"code", "message", "details"}} (docs/03-api.md section 1). */
class ApiException extends Exception
{
    /**
     * @param  array<string, mixed>  $details
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status,
        public readonly array $details = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    public static function invalidCredentials(): self
    {
        return new self('invalid_credentials', __('errors.invalid_credentials'), 401);
    }

    public static function forbidden(?string $message = null): self
    {
        return new self('forbidden', $message ?? __('errors.forbidden'), 403);
    }

    public static function notFound(?string $message = null): self
    {
        return new self('not_found', $message ?? __('errors.not_found'), 404);
    }

    public static function conflict(?string $message = null): self
    {
        return new self('conflict', $message ?? __('errors.conflict'), 409);
    }

    /** @param  array<string, mixed>  $details */
    public static function planLimitReached(array $details = []): self
    {
        return new self('plan_limit_reached', __('errors.plan_limit_reached'), 402, $details);
    }

    public static function invalidActivationCode(): self
    {
        return new self('invalid_activation_code', __('errors.invalid_activation_code'), 422);
    }

    /** @param  string  $reason  disabled|subscription|unknown */
    public static function deviceNotActivated(string $reason): self
    {
        return new self('device_not_activated', __('errors.device_not_activated'), 403, ['reason' => $reason]);
    }

    public static function notImplemented(): self
    {
        return new self('not_implemented', __('errors.not_implemented'), 501);
    }

    public static function twoFactorRequired(): self
    {
        return new self('two_factor_required', __('errors.two_factor_required'), 403);
    }

    /** @param  array<string, mixed>  $details */
    public static function rateLimited(int $retryAfter, ?string $message = null, array $details = []): self
    {
        return new self('rate_limited', $message ?? __('errors.rate_limited'), 429, ['retry_after' => $retryAfter] + $details, ['Retry-After' => (string) $retryAfter]);
    }

    /** @param  array<string, mixed>  $details */
    public static function validation(string $message, array $details = []): self
    {
        return new self('validation_failed', $message, 422, $details);
    }
}
