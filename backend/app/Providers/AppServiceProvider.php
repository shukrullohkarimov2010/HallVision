<?php

namespace App\Providers;

use App\Support\CurrentOrganization;
use App\Support\PermissionMatrix;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(CurrentOrganization::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        PermissionMatrix::register();

        // OpenAPI docs (/docs/api): open in local/testing, restricted elsewhere (see Scramble config).
        Gate::define('viewApiDocs', fn ($user = null) => app()->environment(['local', 'testing']));

        // docs/01 section 8: general API 120/min per user.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        // Public auth endpoints: generic per-IP cap; brute-force lockout lives in LoginThrottle.
        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));

        // Password reset link points to the SPA (/reset?token=&login=).
        ResetPassword::createUrlUsing(fn ($user, string $token) => rtrim((string) config('app.frontend_url'), '/').'/reset?'.http_build_query([
            'token' => $token,
            'login' => $user->email,
        ]));
    }
}
