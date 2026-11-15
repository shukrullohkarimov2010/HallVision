<?php

namespace App\Services\Tables;

/** What a state machine call did: the new state, the events to record and the sessions to close. */
final class TransitionResult
{
    /** @var list<FsmEvent> */
    public array $events = [];

    /** @var list<FsmSession> sessions closed by this step, oldest first (the open one is `$state->session`) */
    public array $closedSessions = [];

    /** False when the call was refused (late observation, action not applicable to the current status). */
    public bool $applied = true;

    public bool $dropped = false;

    public function __construct(public TableFsmState $state) {}

    public function event(FsmEvent $event): void
    {
        $this->events[] = $event;
    }

    /** Whether the status (or anything visible) changed, i.e. whether a broadcast is worthwhile. */
    public function hasEvents(): bool
    {
        return $this->events !== [];
    }

    public static function refused(TableFsmState $state): self
    {
        $r = new self($state);
        $r->applied = false;

        return $r;
    }
}
