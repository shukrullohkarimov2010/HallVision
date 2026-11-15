<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A device or camera changed its liveness (event types device.online / device.offline / camera.online / camera.offline).
 * Dispatched after the commit; the notification engine (T22) and broadcasting (T20) listen to it.
 */
class EdgeHealthChanged
{
    use Dispatchable;

    public function __construct(
        public readonly int $organizationId,
        public readonly int $venueId,
        public readonly string $type,
        public readonly int $eventId,
        public readonly int $edgeDeviceId,
    ) {}
}
