<?php

namespace App\Console\Commands;

use App\Services\Reports\ScheduledReports;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Hourly: at 08:00 local time of a venue writes the daily report for yesterday and, on Mondays, the weekly report
 * for the previous week (docs/01 section 7); only for organizations whose plan has `ai_reports`.
 */
class GenerateAiReports extends Command
{
    protected $signature = 'reports:generate {--venue= : only this venue id (any hour)} {--now= : pretend it is this UTC instant (Y-m-d H:i)}';

    protected $description = 'Generate the scheduled AI reports (daily 08:00 venue time, weekly on Mondays)';

    public function handle(ScheduledReports $reports): int
    {
        $now = $this->option('now') ? CarbonImmutable::parse((string) $this->option('now'), 'UTC') : CarbonImmutable::now();
        $count = $reports->run($now, $this->option('venue') ? (int) $this->option('venue') : null);
        $this->info("reports={$count}");

        return self::SUCCESS;
    }
}
