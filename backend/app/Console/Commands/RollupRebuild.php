<?php

namespace App\Console\Commands;

use App\Models\Venue;
use App\Services\Analytics\RollupService;
use App\Support\Tenant;
use Illuminate\Console\Command;

/** Rebuilds hourly, daily and waiter metrics for an arbitrary period: rollup:rebuild --venue=1 --from=2026-11-01 --to=2026-11-15 */
class RollupRebuild extends Command
{
    protected $signature = 'rollup:rebuild {--venue= : venue id (default: all venues)} {--from= : local date Y-m-d} {--to= : local date Y-m-d (default: today)}';

    protected $description = 'Rebuild metrics_hourly, metrics_daily and waiter_metrics_daily for a period';

    public function handle(RollupService $rollup): int
    {
        $from = (string) $this->option('from');
        $to = (string) ($this->option('to') ?: now()->toDateString());
        foreach ([$from, $to] as $d) {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                $this->error('--from and --to must be Y-m-d');

                return self::FAILURE;
            }
        }
        if ($from > $to) {
            $this->error('--from must not be after --to');

            return self::FAILURE;
        }

        $venues = Tenant::withoutScope(fn () => Venue::query()->when($this->option('venue'), fn ($q, $id) => $q->whereKey($id))->get());
        foreach ($venues as $venue) {
            $days = $rollup->rebuild($venue, $from, $to);
            $this->line("venue {$venue->id}: {$days} day(s)");
        }

        return self::SUCCESS;
    }
}
