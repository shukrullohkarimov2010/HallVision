<?php

namespace App\Jobs;

use App\Models\Table;
use App\Models\Venue;
use App\Services\Tables\Observation;
use App\Services\Tables\ObservationProcessor;
use App\Support\Metrics;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Applies a validated batch of observations (docs/03 section 10): grouped by table, ordered by occurred_at, one
 * transaction per table. Safe to run twice: the state machine ignores older observations and events have
 * deterministic uuids.
 */
class ProcessObservationsBatch implements ShouldQueue
{
    use Dispatchable, Queueable;

    public const QUEUE = 'observations';

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [2, 10];

    /**
     * @param  list<array{uuid: string, camera_id: int, table_id: int, occurred_at: string, people_count: int, staff_count: int, tableware: bool|null, confidence: float, occluded: bool}>  $items
     */
    public function __construct(public array $items)
    {
        $this->onQueue(self::QUEUE);
    }

    public function handle(ObservationProcessor $processor): void
    {
        $byTable = [];
        foreach ($this->items as $i) {
            $byTable[$i['table_id']][] = $i;
        }

        // organization and venue of every table of the batch in two queries (they were one lookup each per table)
        $tables = Tenant::withoutScope(fn () => Table::withTrashed()->whereIn('id', array_keys($byTable))->get(['id', 'organization_id', 'venue_id']))->keyBy('id');
        $venues = Tenant::withoutScope(fn () => Venue::query()->whereIn('id', $tables->pluck('venue_id')->unique()->all())->get())->keyBy('id');

        foreach ($byTable as $tableId => $items) {
            $observations = array_map(fn (array $i) => new Observation(
                CarbonImmutable::parse($i['occurred_at'])->utc(),
                $i['people_count'],
                $i['staff_count'],
                $i['tableware'],
                (float) $i['confidence'],
                (bool) $i['occluded'],
                $i['camera_id'],
                $i['uuid'],
            ), $items);

            // the processed uuids are remembered in the table's fsm_state, committed together with the new state
            $table = $tables->get($tableId);
            $processor->processBatch((int) $tableId, $observations, null, $table?->organization_id, $table === null ? null : $venues->get($table->venue_id));
        }

        // Observation -> committed state latency for /metrics (docs/08 section 8 target: p95 <= 3 s).
        $now = CarbonImmutable::now();
        Metrics::observeObservationLatency(array_map(
            fn (array $i) => $now->diffInMilliseconds(CarbonImmutable::parse($i['occurred_at'])->utc(), true) / 1000,
            $this->items,
        ));
    }
}
