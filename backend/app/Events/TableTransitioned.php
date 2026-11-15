<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched after the transaction that changed a table has committed. T20 (broadcasting) and T22 (notification rules)
 * listen to it. `live` is false for replayed history: no notifications and no clips for it (docs/06 section 1).
 */
class TableTransitioned
{
    use Dispatchable;

    /** @param  list<int>  $eventIds ids of the newly written table_events, oldest first */
    public function __construct(
        public readonly int $organizationId,
        public readonly int $venueId,
        public readonly int $tableId,
        public readonly array $eventIds,
        public readonly bool $live,
    ) {}
}
