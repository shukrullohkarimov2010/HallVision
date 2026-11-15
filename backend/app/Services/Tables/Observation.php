<?php

namespace App\Services\Tables;

use Carbon\CarbonImmutable;

/** One observation from an edge agent for one table (docs/03 section 10). */
final class Observation
{
    public function __construct(
        public readonly CarbonImmutable $occurredAt,
        public readonly int $peopleCount,
        public readonly int $staffCount,
        public readonly ?bool $tableware,
        public readonly float $confidence = 1.0,
        public readonly bool $occluded = false,
        public readonly ?int $cameraId = null,
        public readonly ?string $uuid = null,
    ) {}

    /** Guests = people minus staff (docs/06 section 1). */
    public function guests(): int
    {
        return max(0, $this->peopleCount - $this->staffCount);
    }

    /** Low-confidence or occluded frames can only say "no change". */
    public function isTrusted(): bool
    {
        return $this->confidence >= TableStateMachine::MIN_CONFIDENCE && ! $this->occluded;
    }
}
