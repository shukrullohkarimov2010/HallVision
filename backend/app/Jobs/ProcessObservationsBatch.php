<?php

namespace App\Jobs;

use App\Services\Tables\Observation;
use App\Services\Tables\ObservationProcessor;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Applies a validated batch of observations (docs/03 section 10): grouped by table, ordered by occurred_at, one
 * transaction per table. Safe to run twice: the state machine ignores older observations and events have
 * deterministic uuids.
 */
class ProcessObservationsBatch implements ShouldQueue
{
    use Dispatchable, Queueable;

    public const QUEUE = 'observations';

    /** How long a processed uuid is remembered for duplicate detection (the edge outbox keeps data for 72 h). */
    public const DEDUPE_TTL_HOURS = 80;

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

            $processor->processBatch((int) $tableId, $observations);

            foreach ($items as $i) { // remembered only after the table committed
                Cache::put(self::cacheKey($i['uuid']), 1, now()->addHours(self::DEDUPE_TTL_HOURS));
            }
        }
    }

    public static function cacheKey(string $uuid): string
    {
        return 'obs:'.$uuid;
    }
}
