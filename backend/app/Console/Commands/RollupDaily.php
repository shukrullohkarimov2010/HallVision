<?php

namespace App\Console\Commands;

use App\Models\Venue;
use App\Services\Analytics\RollupService;
use App\Support\Tenant;
use Illuminate\Console\Command;

/**
 * Recalculates metrics_daily and waiter_metrics_daily for yesterday and today (venue-local dates) or for `--date`.
 * It runs every hour, so every venue gets its previous day finalized right after local midnight in any time zone.
 */
class RollupDaily extends Command
{
    protected $signature = 'rollup:daily {--venue= : only this venue id} {--date= : local date Y-m-d (default: yesterday and today)}';

    protected $description = 'Recalculate metrics_daily and waiter_metrics_daily';

    public function handle(RollupService $rollup): int
    {
        $date = $this->option('date');
        if ($date !== null && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date)) {
            $this->error('--date must be Y-m-d');

            return self::FAILURE;
        }

        $venues = Tenant::withoutScope(fn () => Venue::query()->when($this->option('venue'), fn ($q, $id) => $q->whereKey($id))->get());
        foreach ($venues as $venue) {
            $date !== null ? $rollup->day($venue, (string) $date) : $rollup->recentDays($venue);
        }
        $this->info('venues='.$venues->count());

        return self::SUCCESS;
    }
}
