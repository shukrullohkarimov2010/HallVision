<?php

namespace App\Providers;

use App\Services\Edge\DeviceActivation;
use App\Services\Notifications\Channels\FcmChannel;
use App\Services\Notifications\Channels\StubChannel;
use App\Services\Notifications\Channels\WebPushChannel;
use App\Support\CurrentOrganization;
use App\Support\PermissionMatrix;
use Dedoc\Scramble\ScrambleServiceProvider;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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

        // OpenAPI generator (dedoc/scramble, excluded from package discovery in composer.json): it costs ~35-40 ms of
        // boot time on every request, so it is only registered where it is used: the docs routes and the console
        // (scramble:export, tests, route listings). All other HTTP requests, i.e. the edge/API hot path, skip it.
        if ($this->app->runningInConsole() || $this->app->runningUnitTests() || $this->app->make('request')->is('docs/*')) {
            $this->app->register(ScrambleServiceProvider::class);
        }

        // Notification channels by type (docs/06 section 4.4); tests swap them for fakes.
        $this->app->bind('notifications.channel.fcm', FcmChannel::class);
        $this->app->bind('notifications.channel.webpush', WebPushChannel::class);
        foreach (['screen', 'telegram', 'sms', 'email'] as $stub) {
            $this->app->bind("notifications.channel.$stub", StubChannel::class);
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        PermissionMatrix::register();

        // Guard `edge`: Bearer hv_<id>_<secret> -> edge_devices.token_hash = sha256(token) (docs/03 section 10).
        Auth::viaRequest('edge-token', fn (Request $request) => DeviceActivation::deviceForToken($request->bearerToken()));
        // docs/01 section 8: edge 600/min per device; activation is public, so it is capped per IP.
        RateLimiter::for('edge', fn (Request $request) => Limit::perMinute(600)->by('edge:'.($request->user('edge')?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('edge-activate', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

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
