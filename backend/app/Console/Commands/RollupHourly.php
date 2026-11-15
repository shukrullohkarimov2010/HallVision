<?php

namespace App\Console\Commands;

use App\Models\Venue;
use App\Services\Analytics\RollupService;
use App\Support\Tenant;
use Illuminate\Console\Command;

/** Hourly: recalculates the previous and the current hour of every venue (idempotent, docs/06 section 5). */
class RollupHourly extends Command
{
    protected $signature = 'rollup:hourly {--venue= : only this venue id}';

    protected $description = 'Recalculate metrics_hourly for the previous and the current hour';

    public function handle(RollupService $rollup): int
    {
        $venues = Tenant::withoutScope(fn () => Venue::query()->when($this->option('venue'), fn ($q, $id) => $q->whereKey($id))->get());
        foreach ($venues as $venue) {
            $rollup->recentHours($venue);
        }
        $this->info('venues='.$venues->count());

        return self::SUCCESS;
    }
}
