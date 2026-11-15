<?php

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;

/** Renders every API error as {"error": {"code", "message", "details"}} (docs/03-api.md section 1). */
class ApiExceptionRenderer
{
    public static function register(Exceptions $exceptions): void
    {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*', 'broadcasting/*') || $request->expectsJson());

        $exceptions->render(fn (ApiException $e, Request $r) => self::json($e->errorCode, $e->getMessage(), $e->status, $e->details, $e->headers));

        $exceptions->render(function (ValidationException $e, Request $r) {
            return self::json('validation_failed', $e->validator->errors()->first() ?: __('errors.validation_failed'), 422, $e->errors());
        });

        $exceptions->render(fn (AuthenticationException $e, Request $r) => self::json('unauthenticated', __('errors.unauthenticated'), 401));

        $exceptions->render(fn (AuthorizationException|AccessDeniedHttpException $e, Request $r) => self::json('forbidden', __('errors.forbidden'), 403));

        $exceptions->render(fn (ModelNotFoundException|NotFoundHttpException $e, Request $r) => self::json('not_found', __('errors.not_found'), 404));

        $exceptions->render(function (TooManyRequestsHttpException $e, Request $r) {
            return self::json('rate_limited', __('errors.rate_limited'), 429, [], $e->getHeaders());
        });

        $exceptions->render(fn (InvalidSignatureException $e, Request $r) => self::json('forbidden', __('errors.forbidden'), 403));

        $exceptions->render(function (HttpExceptionInterface $e, Request $r) {
            if ($e->getStatusCode() === 429) {
                return self::json('rate_limited', __('errors.rate_limited'), 429, [], $e->getHeaders());
            }

            return $e->getStatusCode() >= 500
                ? self::json('server_error', __('errors.server_error'), $e->getStatusCode())
                : self::json('not_found', $e->getMessage() ?: __('errors.not_found'), $e->getStatusCode(), [], $e->getHeaders());
        });

        $exceptions->render(function (Throwable $e, Request $r) {
            if (config('app.debug')) {
                return null; // keep Laravel's debug output while developing
            }

            return self::json('server_error', __('errors.server_error'), 500);
        });
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  array<string, string|list<string>>  $headers
     */
    public static function json(string $code, string $message, int $status, array $details = [], array $headers = []): JsonResponse
    {
        return response()->json(
            ['error' => ['code' => $code, 'message' => $message, 'details' => (object) $details]],
            $status,
            $headers,
        );
    }
}
