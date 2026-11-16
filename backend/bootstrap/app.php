<?php

use App\Exceptions\ApiExceptionRenderer;
use App\Http\Controllers\MetricsController;
use App\Http\Middleware\EdgeServerTime;
use App\Http\Middleware\EnsureEdgeDevice;
use App\Http\Middleware\EnsureOrganization;
use App\Http\Middleware\EnsureOrganizationActive;
use App\Http\Middleware\EnsurePlanFeature;
use App\Http\Middleware\EnsureTwoFactor;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // Edge API lives under its own prefix and auth guard (docs/03 section 10).
            Route::middleware('api')->prefix('api/edge/v1')->name('edge.')->group(base_path('routes/edge.php'));
            // Prometheus scrape endpoint, Bearer METRICS_TOKEN (docs/01 section 9); no session, no tenant.
            Route::get('metrics', MetricsController::class)->middleware('throttle:60,1')->name('metrics');
        },
    )
    // POST /broadcasting/auth with the Sanctum bearer token (docs/03 section 11).
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['middleware' => ['api', 'auth:sanctum']])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        $middleware->api(prepend: [EdgeServerTime::class, SetLocale::class]);
        // Authenticated edge routes: token guard, device/subscription gate, rate limit.
        $middleware->group('edge', ['auth:edge', EnsureEdgeDevice::class, 'throttle:edge']);
        $middleware->alias([
            'org' => EnsureOrganization::class,
            'org.active' => EnsureOrganizationActive::class,
            'plan.feature' => EnsurePlanFeature::class,
            '2fa' => EnsureTwoFactor::class,
        ]);
        // The tenant must be known before route-model binding runs, otherwise every binding is a 404.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsureOrganization::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        ApiExceptionRenderer::register($exceptions);
    })->create();
