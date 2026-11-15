<?php

namespace Tests\Support;

use App\Enums\TableStatus;
use App\Services\Tables\FsmEvent;
use App\Services\Tables\FsmSession;
use App\Services\Tables\Observation;
use App\Services\Tables\TableFsmState;
use App\Services\Tables\TableStateMachine;
use App\Services\Tables\TransitionResult;
use App\Services\Tables\VenueThresholds;
use Carbon\CarbonImmutable;

/**
 * Scenario driver for TableStateMachine tests (docs/08 section 3): time is seconds from a fixed base,
 * `g` guests, `s` staff, `w` tableware. Collects every event and every closed session.
 */
final class FsmSim
{
    public const BASE = '2026-11-15T14:00:00Z';

    public TableFsmState $state;

    public TableStateMachine $fsm;

    /** @var list<FsmEvent> */
    public array $events = [];

    /** @var list<FsmSession> */
    public array $closed = [];

    public CarbonImmutable $base;

    public function __construct(public VenueThresholds $th = new VenueThresholds, TableStatus $status = TableStatus::Free)
    {
        $this->base = CarbonImmutable::parse(self::BASE);
        $this->fsm = new TableStateMachine;
        $this->state = new TableFsmState;
        $this->state->status = $status;
        $this->state->statusSince = $this->base;
    }

    public function at(int|float $t): CarbonImmutable
    {
        return $this->base->addMilliseconds((int) round($t * 1000));
    }

    public function obs(int|float $t, int $g = 0, int $s = 0, ?bool $w = null, float $conf = 1.0, bool $occluded = false): TransitionResult
    {
        return $this->take($this->fsm->apply($this->state, new Observation($this->at($t), $g + $s, $s, $w, $conf, $occluded, 11), $this->th));
    }

    /** Observations every `$step` seconds from `$from` to `$to` inclusive with constant values. */
    public function run(int|float $from, int|float $to, int $g = 0, int $s = 0, ?bool $w = null, float $conf = 1.0, int|float $step = 1): self
    {
        for ($t = $from; $t <= $to + 1e-9; $t += $step) {
            $this->obs($t, $g, $s, $w, $conf);
        }

        return $this;
    }

    public function tick(int|float $t, bool $cameraOffline = false): TransitionResult
    {
        return $this->take($this->fsm->tick($this->state, $this->at($t), $this->th, $cameraOffline));
    }

    public function manual(int|float $t, TableStatus $target, ?int $user = null, ?string $reason = null): TransitionResult
    {
        return $this->take($this->fsm->manual($this->state, $target, $this->at($t), $this->th, $user, $reason));
    }

    public function serviceStarted(int|float $t, ?int $user = null): TransitionResult
    {
        return $this->take($this->fsm->serviceStarted($this->state, $this->at($t), $user));
    }

    public function cleaned(int|float $t, ?int $user = null): TransitionResult
    {
        return $this->take($this->fsm->cleaned($this->state, $this->at($t), $user));
    }

    private function take(TransitionResult $r): TransitionResult
    {
        if ($r->applied || $r->dropped) {
            $this->state = $r->state;
        }
        array_push($this->events, ...$r->events);
        array_push($this->closed, ...$r->closedSessions);

        return $r;
    }

    public function status(): TableStatus
    {
        return $this->state->status;
    }

    /** @return list<string> */
    public function types(): array
    {
        return array_map(fn (FsmEvent $e) => $e->type->value, $this->events);
    }

    public function session(): ?FsmSession
    {
        return $this->state->session;
    }

    /** Seconds from base of an instant (or null). */
    public function sec(?CarbonImmutable $d): ?float
    {
        return $d === null ? null : ($d->getTimestampMs() - $this->base->getTimestampMs()) / 1000;
    }

    // --- ready-made situations (use_tableware=true, mode both, free at t=0)

    /** Guests sit at t=0 (confirmed at t=20), last observation at t=20. */
    public function seated(): self
    {
        return $this->run(0, 20, g: 2);
    }

    /** Seated at 0, staff 21..24 -> serving since 21; last observation at t=30 with guests. */
    public function serving(): self
    {
        return $this->seated()->run(21, 24, g: 2, s: 1)->run(25, 30, g: 2);
    }

    /** Serving, guests gone from t=31, confirmed at t=91 with dishes -> cleaning since 31; last observation at 91. */
    public function cleaning(): self
    {
        return $this->serving()->run(31, 91, g: 0, w: true);
    }
}
