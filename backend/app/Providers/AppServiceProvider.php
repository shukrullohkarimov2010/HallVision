<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // OpenAPI docs (/docs/api): open in local/testing, restricted elsewhere (see Scramble config).
        Gate::define('viewApiDocs', fn ($user = null) => app()->environment(['local', 'testing']));
    }
}
