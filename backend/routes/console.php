<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('subscriptions:check')->daily();
Schedule::command('devices:check-offline')->everyMinute()->withoutOverlapping();
Schedule::command('tables:tick')->everyFiveSeconds()->withoutOverlapping(1);
Schedule::command('clips:purge')->hourly()->withoutOverlapping();
Schedule::command('rollup:hourly')->hourlyAt(2)->withoutOverlapping();
Schedule::command('rollup:daily')->hourlyAt(10)->withoutOverlapping();
Schedule::command('reports:generate')->hourlyAt(15)->withoutOverlapping();
Schedule::command('forecasts:purge')->dailyAt('03:20')->withoutOverlapping();
