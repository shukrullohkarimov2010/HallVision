<?php

namespace App\Console\Commands;

use App\Models\Forecast;
use App\Support\Tenant;
use Illuminate\Console\Command;

/** Daily: the stored forecasts live 7 days (docs/02 section 12). */
class PurgeForecasts extends Command
{
    public const KEEP_DAYS = 7;

    protected $signature = 'forecasts:purge';

    protected $description = 'Delete forecasts older than 7 days';

    public function handle(): int
    {
        $deleted = Tenant::withoutScope(fn () => Forecast::query()->where('created_at', '<', now()->subDays(self::KEEP_DAYS))->delete());
        $this->info("deleted={$deleted}");

        return self::SUCCESS;
    }
}
