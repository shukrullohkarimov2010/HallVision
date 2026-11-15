<?php

namespace App\Services\Tables;

use Carbon\CarbonImmutable;

/** Working copy of a `table_sessions` row inside the state machine (docs/06 section 3). */
final class FsmSession
{
    public ?int $id = null;

    public ?CarbonImmutable $firstServiceAt = null;

    public ?CarbonImmutable $leftAt = null;

    public ?CarbonImmutable $cleaningStartedAt = null;

    public ?CarbonImmutable $cleanedAt = null;

    public ?CarbonImmutable $closedAt = null;

    public int $guestsPeak = 0;

    public ?float $guestsAvg = null;

    public ?int $waitSeconds = null;

    public ?int $serviceSeconds = null;

    public ?int $cleaningSeconds = null;

    public ?int $turnoverSeconds = null;

    public ?int $waiterUserId = null;

    /** @var array<string, bool> wait_exceeded, long_stay, false_alarm, manual, never_served, stale */
    public array $flags = [];

    /** True when a field changed since the row was loaded / created (the processor writes only dirty sessions). */
    public bool $dirty = true;

    public function __construct(
        public readonly CarbonImmutable $seatedAt,
        public string $source = 'ai',
    ) {}

    public function flag(string $name): bool
    {
        return ($this->flags[$name] ?? false) === true;
    }

    public function setFlag(string $name): void
    {
        $this->flags[$name] = true;
        $this->dirty = true;
    }
}
