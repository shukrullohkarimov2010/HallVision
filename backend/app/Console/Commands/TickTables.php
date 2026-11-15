<?php

namespace App\Console\Commands;

use App\Models\Table;
use App\Models\TableRoi;
use App\Models\Venue;
use App\Services\Notifications\RuleEngine;
use App\Services\Tables\ObservationProcessor;
use App\Services\Tables\TableStateMachine;
use App\Services\Tables\VenueThresholds;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Every 5 s: the clock-driven part of the state machine (docs/06 section 2) - wait_exceeded, long_stay,
 * "no observations -> unknown", "camera offline -> unknown". At most 500 tables per run; the next run continues after
 * the last table of the previous one, so every table is visited even in a large installation.
 */
class TickTables extends Command
{
    public const BATCH = 500;

    protected $signature = 'tables:tick';

    protected $description = 'Evaluate timers and silence of active tables';

    public function handle(ObservationProcessor $processor, TableStateMachine $fsm, RuleEngine $rules): int
    {
        $lock = Cache::lock('tables:tick', 20);
        if (! $lock->get()) {
            return self::SUCCESS; // the previous run is still going
        }

        try {
            [$visited, $changed] = Tenant::withoutScope(fn () => $this->tickBatch($processor, $fsm, CarbonImmutable::now()));
            // Repeats, escalations, cleaning SLA and camera alerts run on the same clock (docs/06 section 2).
            $rules->tick(CarbonImmutable::now());
            $this->info("visited={$visited} changed={$changed}");
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }

    /** @return array{0: int, 1: int} */
    private function tickBatch(ObservationProcessor $processor, TableStateMachine $fsm, CarbonImmutable $now): array
    {
        $cursor = (int) Cache::get('tables:tick:cursor', 0);
        $tables = Table::query()
            ->where('is_active', true)
            ->where('status', '!=', 'unknown')
            ->where('id', '>', $cursor)
            ->orderBy('id')
            ->limit(self::BATCH)
            ->get();

        Cache::put('tables:tick:cursor', $tables->count() < self::BATCH ? 0 : (int) $tables->last()?->id, now()->addHour());
        if ($tables->isEmpty()) {
            return [0, 0];
        }

        $offline = TableRoi::query()->where('is_active', true)->whereHas('camera', fn ($q) => $q->where('status', 'offline'))
            ->whereIn('table_id', $tables->modelKeys())->pluck('table_id')->flip();
        $venues = Venue::query()->whereIn('id', $tables->pluck('venue_id')->unique())->get()->keyBy('id');
        $thresholds = [];
        $changed = 0;

        foreach ($tables as $table) {
            $venue = $venues->get($table->venue_id);
            if ($venue === null) {
                continue;
            }
            $th = $thresholds[$venue->id] ??= VenueThresholds::fromVenue($venue);
            $cameraOffline = $offline->has($table->id);

            // Cheap in-memory check first; the locked transaction only runs when something would happen.
            if (! $fsm->tick($processor->load($table), $now, $th, $cameraOffline)->hasEvents()) {
                continue;
            }
            $processor->tick($table->id, $cameraOffline, $now);
            $changed++;
        }

        return [$tables->count(), $changed];
    }
}
