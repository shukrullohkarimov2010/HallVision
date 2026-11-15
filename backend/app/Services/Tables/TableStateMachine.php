<?php

namespace App\Services\Tables;

use App\Enums\EventSource;
use App\Enums\EventType;
use App\Enums\TableStatus;
use Carbon\CarbonImmutable;

/**
 * Table state machine (docs/06-business-logic.md section 1). Pure: no database, no clock, no queue.
 * All thresholds are measured on `occurred_at` of the observations, so replaying an offline buffer
 * gives the same result as processing the observations live.
 *
 * Numbers in comments (#1..#12) refer to the transition table in docs/06.
 */
final class TableStateMachine
{
    /** Below this confidence an observation can only say "no change" (docs/06 "Антидребезг"). */
    public const MIN_CONFIDENCE = 0.4;

    /** #2/#7: staff must stay in the ROI this long before "waiter cleaning the table" counts (use_tableware=false). */
    public const STAFF_CLEANING_SECONDS = 10;

    /** A table in `serving` for this long without any change is considered stuck. */
    public const STALE_SERVING_SECONDS = 28800;

    public const MAX_DURATION = 86400;

    private const OCCUPIED = [TableStatus::Seated, TableStatus::Waiting, TableStatus::Serving, TableStatus::Cleaning];

    // ------------------------------------------------------------------ observations

    public function apply(TableFsmState $state, Observation $o, VenueThresholds $t): TransitionResult
    {
        $st = clone $state;
        $r = new TransitionResult($st);
        $at = $o->occurredAt;

        if ($st->lastObsAt !== null && $at->lt($st->lastObsAt)) { // late observation: dropped and counted
            $st->lateDropped++;
            $r->applied = false;
            $r->dropped = true;

            return $r;
        }
        $st->lastObsAt = $at; // any observation proves the camera is alive

        if (! $o->isTrusted()) {
            return $r;
        }

        if ($st->lockedUntil !== null) { // #11: manual hold suppresses automatic transitions
            if ($st->isLocked($at)) {
                $st->resetCounters();

                return $r;
            }
            $st->lockedUntil = null;
        }

        if ($st->status === TableStatus::Unknown) {
            $this->recover($st, $r, $o);
        }

        $this->observe($st, $r, $o, $t);
        $this->timers($st, $r, $at, $t, $o);

        return $r;
    }

    private function observe(TableFsmState $st, TransitionResult $r, Observation $o, VenueThresholds $t): void
    {
        match ($st->status) {
            TableStatus::Free, TableStatus::Reserved => $this->observeFree($st, $r, $o, $t),
            TableStatus::Seated, TableStatus::Waiting => $this->observeSeated($st, $r, $o, $t),
            TableStatus::Serving => $this->observeServing($st, $r, $o, $t),
            TableStatus::Cleaning => $this->observeCleaning($st, $r, $o, $t),
            TableStatus::Unknown => null,
        };
    }

    /** #1: guests present continuously for seat_confirm_sec. */
    private function observeFree(TableFsmState $st, TransitionResult $r, Observation $o, VenueThresholds $t): void
    {
        $g = $o->guests();
        $at = $o->occurredAt;
        $this->trackStaff($st, $o);

        if ($g < 1) { // a short visit is forgotten; staff alone changes nothing
            $st->presenceSince = null;
            $st->acc = null;

            return;
        }

        $st->presenceSince ??= $at;
        $st->lastGuestSeenAt = $at;
        $this->accumulate($st, $g, $at);

        if ($this->elapsed($at, $st->presenceSince) >= $t->seatConfirm) {
            $this->seat($st, $r, $o, $st->presenceSince);
            $this->checkService($st, $r, $o, $t);
        }
    }

    /** #2, #5, #6 for seated / waiting. */
    private function observeSeated(TableFsmState $st, TransitionResult $r, Observation $o, VenueThresholds $t): void
    {
        $this->trackOccupied($st, $o);
        $this->trackStaff($st, $o);
        $this->checkService($st, $r, $o, $t);
        $this->checkLeave($st, $r, $o, $t);
    }

    private function observeServing(TableFsmState $st, TransitionResult $r, Observation $o, VenueThresholds $t): void
    {
        $this->trackOccupied($st, $o);
        $this->trackStaff($st, $o);
        $this->checkLeave($st, $r, $o, $t);
    }

    /** #7 (free after cleaning) and #8 (new guests before the table was cleaned). */
    private function observeCleaning(TableFsmState $st, TransitionResult $r, Observation $o, VenueThresholds $t): void
    {
        $g = $o->guests();
        $at = $o->occurredAt;

        if ($g >= 1) {
            $st->presenceSince ??= $at;
            $st->lastGuestSeenAt = $at;
            $this->accumulate($st, $g, $at);
        } else {
            $st->presenceSince = null;
            $st->acc = null;
        }

        if ($st->presenceSince !== null && $this->elapsed($at, $st->presenceSince) >= $t->seatConfirm) { // #8
            $this->reseat($st, $r, $o);

            return;
        }

        if ($t->useTableware) { // #7a
            if ($o->tableware === false) {
                $st->tablewareFalseSince ??= $at;
            } elseif ($o->tableware === true) {
                $st->tablewareFalseSince = null;
            }
            $since = $st->tablewareFalseSince;
            if ($since !== null && $this->elapsed($at, $since) >= $t->freeConfirm) {
                $this->finishCleaning($st, $r, $since->addSeconds($t->freeConfirm), $at, EventSource::Ai, null, $o);
            }

            return;
        }

        // #7b: a waiter was in the ROI for >= 10 s and has been gone for free_confirm_sec.
        if ($o->staffCount >= 1) {
            $st->staffSince ??= $at;
            $st->staffAbsentSince = null;
            if ($st->staffSeenInCleaningAt !== null || $this->elapsed($at, $st->staffSince) >= self::STAFF_CLEANING_SECONDS) {
                $st->staffSeenInCleaningAt = $at;
            }

            return;
        }
        $st->staffSince = null;
        if ($st->staffSeenInCleaningAt !== null) {
            $absent = $st->staffAbsentSince ??= $at;
            if ($this->elapsed($at, $absent) >= $t->freeConfirm) {
                $this->finishCleaning($st, $r, $absent->addSeconds($t->freeConfirm), $at, EventSource::Ai, null, $o);
            }
        }
    }

    // ------------------------------------------------------------------ transitions

    /** #1 / #8 (second half): opens a session; seated_at is the start of the continuous presence. */
    private function seat(TableFsmState $st, TransitionResult $r, Observation $o, CarbonImmutable $seatedAt): void
    {
        $from = $st->status;
        $session = new FsmSession($seatedAt);
        $session->guestsPeak = (int) ($st->acc['peak'] ?? $o->guests());
        $st->session = $session;
        $st->status = TableStatus::Seated;
        $st->statusSince = $seatedAt;
        $acc = $st->acc;
        $staffSince = $st->staffSince;
        $st->resetCounters();
        $st->acc = $acc; // the guest statistics of the presence window belong to the new session
        $st->staffSince = $staffSince;
        $st->lastGuestSeenAt = $o->occurredAt;

        $r->event($this->event(EventType::TableSeated, $seatedAt, $from, TableStatus::Seated, ['guests' => $o->guests()], $o));
    }

    /** #8: the table was never marked clean: close that session unfinished and start a new one. */
    private function reseat(TableFsmState $st, TransitionResult $r, Observation $o): void
    {
        $seatedAt = $st->presenceSince ?? $o->occurredAt;
        if ($st->session !== null) {
            $st->session->cleanedAt = null;
            $this->close($st, $r, $o->occurredAt);
        }
        $this->seat($st, $r, $o, $seatedAt);
    }

    /** #2 / #4: staff in the ROI for serve_confirm_sec. */
    private function checkService(TableFsmState $st, TransitionResult $r, Observation $o, VenueThresholds $t): void
    {
        // Staff next to an empty table (the guests are already leaving) is not service.
        if (! in_array($st->status, [TableStatus::Seated, TableStatus::Waiting], true) || $st->session === null || $st->staffSince === null || $st->emptySince !== null) {
            return;
        }
        if ($this->elapsed($o->occurredAt, $st->staffSince) < $t->serveConfirm) {
            return;
        }

        $first = $st->staffSince->gt($st->session->seatedAt) ? $st->staffSince : $st->session->seatedAt;
        $this->startService($st, $r, $first, EventSource::Ai, null, $o);
    }

    private function startService(TableFsmState $st, TransitionResult $r, CarbonImmutable $first, EventSource $source, ?int $userId, ?Observation $o = null): void
    {
        $session = $st->session;
        if ($session === null) {
            return;
        }
        $from = $st->status;
        $session->firstServiceAt = $first;
        $session->waitSeconds = $this->duration($session->seatedAt, $first);
        $session->waiterUserId = $userId ?? $session->waiterUserId;
        $session->dirty = true;

        $st->status = TableStatus::Serving;
        $st->statusSince = $first;
        $st->staffSince = null;

        $r->event($this->event(EventType::TableServiceStarted, $first, $from, TableStatus::Serving, [
            'wait_seconds' => $session->waitSeconds,
            'was_waiting' => $from === TableStatus::Waiting,
        ], $o, $source, $userId));
    }

    /** #5 / #6: guests gone for leave_confirm_sec. */
    private function checkLeave(TableFsmState $st, TransitionResult $r, Observation $o, VenueThresholds $t): void
    {
        if ($st->emptySince === null || $st->session === null || ! in_array($st->status, [TableStatus::Seated, TableStatus::Waiting, TableStatus::Serving], true)) {
            return;
        }
        if ($this->elapsed($o->occurredAt, $st->emptySince) < $t->leaveConfirm) {
            return;
        }

        $session = $st->session;
        // A service started by the app after the guests had already gone must not end before it began.
        $left = $session->firstServiceAt !== null && $session->firstServiceAt->gt($st->emptySince) ? $session->firstServiceAt : $st->emptySince;
        $from = $st->status;
        $session->leftAt = $left;
        $session->serviceSeconds = $this->duration($session->seatedAt, $left);
        if ($session->firstServiceAt === null) {
            $session->waitSeconds = $this->duration($session->seatedAt, $left);
            $session->flags['never_served'] = true;
        }
        $this->finalizeGuests($st, $session);
        $session->dirty = true;

        // use_tableware=false ignores dishes; unknown dishes are treated as "not proven clean".
        $toCleaning = ! $t->useTableware || $o->tableware !== false;

        if ($toCleaning) { // #5
            $session->cleaningStartedAt = $left;
            $st->status = TableStatus::Cleaning;
            $st->statusSince = $left;
            $st->resetCounters();
            $r->event($this->event(EventType::TableGuestsLeft, $left, $from, null, ['service_seconds' => $session->serviceSeconds], $o));
            $r->event($this->event(EventType::TableCleaningStarted, $left, $from, TableStatus::Cleaning, [], $o));

            return;
        }

        // #6: the table is already clean, no cleaning phase
        $session->cleanedAt = $left;
        $session->turnoverSeconds = 0;
        $r->event($this->event(EventType::TableGuestsLeft, $left, $from, null, ['service_seconds' => $session->serviceSeconds], $o, session: FsmEvent::SESSION_CLOSED));
        $r->event($this->event(EventType::TableCleaned, $left, $from, TableStatus::Free, ['turnover_seconds' => 0], $o, session: FsmEvent::SESSION_CLOSED));
        $this->close($st, $r, $o->occurredAt);
        $st->status = TableStatus::Free;
        $st->statusSince = $left;
        $st->resetCounters();
    }

    /** #7: the table is clean (by observation, or by the "cleaned" action of the app). */
    private function finishCleaning(TableFsmState $st, TransitionResult $r, CarbonImmutable $cleanedAt, CarbonImmutable $closedAt, EventSource $source, ?int $userId, ?Observation $o = null): void
    {
        $session = $st->session;
        if ($session !== null) {
            $session->cleanedAt = $cleanedAt;
            $session->cleaningSeconds = $session->cleaningStartedAt ? $this->duration($session->cleaningStartedAt, $cleanedAt) : null;
            $session->turnoverSeconds = $session->leftAt ? $this->duration($session->leftAt, $cleanedAt) : null;
            $session->dirty = true;
        }
        $r->event($this->event(EventType::TableCleaned, $cleanedAt, TableStatus::Cleaning, TableStatus::Free, [
            'cleaning_seconds' => $session?->cleaningSeconds,
            'turnover_seconds' => $session?->turnoverSeconds,
        ], $o, $source, $userId, FsmEvent::SESSION_CLOSED));
        $this->close($st, $r, $closedAt);
        $st->status = TableStatus::Free;
        $st->statusSince = $cleanedAt;
        $st->resetCounters();
    }

    /** Moves the open session to the closed list. */
    private function close(TableFsmState $st, TransitionResult $r, CarbonImmutable $closedAt): void
    {
        $session = $st->session;
        if ($session === null) {
            return;
        }
        $session->closedAt = $closedAt;
        $session->dirty = true;
        $r->closedSessions[] = $session;
        $st->session = null;
    }

    // ------------------------------------------------------------------ time

    /**
     * Timers that only need the clock: #3 wait_exceeded, #12 long_stay. Called after every observation (with its
     * occurred_at) and from tick() (with now). The event time is the deadline, not the moment of evaluation,
     * so live processing and replay agree.
     */
    private function timers(TableFsmState $st, TransitionResult $r, CarbonImmutable $at, VenueThresholds $t, ?Observation $o = null): void
    {
        $session = $st->session;
        if ($session === null) {
            return;
        }

        if ($st->status === TableStatus::Seated && $session->firstServiceAt === null) { // #3
            $deadline = $session->seatedAt->addSeconds($t->waitThreshold);
            if ($at->gte($deadline)) {
                $session->setFlag('wait_exceeded');
                $st->status = TableStatus::Waiting;
                $st->statusSince = $deadline;
                $r->event($this->event(EventType::TableWaitExceeded, $deadline, TableStatus::Seated, TableStatus::Waiting, [
                    'threshold_sec' => $t->waitThreshold,
                    'seated_at' => TableFsmState::iso($session->seatedAt),
                ], $o));
            }
        }

        if ($st->status === TableStatus::Serving && ! $session->flag('long_stay')) { // #12
            $deadline = $session->seatedAt->addSeconds($t->longStay);
            if ($at->gte($deadline)) {
                $session->setFlag('long_stay');
                $r->event($this->event(EventType::TableLongStay, $deadline, TableStatus::Serving, TableStatus::Serving, [
                    'threshold_sec' => $t->longStay,
                ], $o));
            }
        }
    }

    /**
     * Clock-driven part: #3, #12, #9 (no observations or camera offline) and the "stuck serving" guard.
     * `$cameraOffline` is supplied by the caller (heartbeat tracking, T18).
     */
    public function tick(TableFsmState $state, CarbonImmutable $now, VenueThresholds $t, bool $cameraOffline = false): TransitionResult
    {
        $st = clone $state;
        $r = new TransitionResult($st);
        if ($st->status === TableStatus::Unknown) {
            return $r;
        }

        $ref = $st->lastObsAt;
        if ($st->statusSince !== null && ($ref === null || $st->statusSince->gt($ref))) {
            $ref = $st->statusSince; // a manual change is a fresh reference point
        }
        $silentAt = $ref?->addSeconds($t->unknownAfter);
        $isUnknown = $cameraOffline || ($silentAt !== null && $now->gte($silentAt));
        $locked = $st->isLocked($now);

        if ($isUnknown) { // #9 works even under a manual hold
            $when = $cameraOffline || $silentAt === null ? $now : ($silentAt->lt($now) ? $silentAt : $now);
            if (! $locked) {
                $this->timers($st, $r, $when, $t);
            }
            $this->toUnknown($st, $r, $when, $cameraOffline ? 'camera_offline' : 'no_observations');

            return $r;
        }

        if ($locked) {
            return $r;
        }

        if ($st->status === TableStatus::Serving && $st->statusSince !== null && $this->elapsed($now, $st->statusSince) >= self::STALE_SERVING_SECONDS) {
            $this->stale($st, $r, $now);

            return $r;
        }

        $this->timers($st, $r, $now, $t);

        return $r;
    }

    private function toUnknown(TableFsmState $st, TransitionResult $r, CarbonImmutable $when, string $reason): void
    {
        $from = $st->status;
        $st->statusBeforeUnknown = $from;
        $st->status = TableStatus::Unknown;
        $st->statusSince = $when;
        $st->resetCounters();
        $r->event($this->event(EventType::TableUnknown, $when, $from, TableStatus::Unknown, ['reason' => $reason], null, EventSource::System));
    }

    /** "Eternal session": serving for 8 hours without change. */
    private function stale(TableFsmState $st, TransitionResult $r, CarbonImmutable $now): void
    {
        $from = $st->status;
        if ($st->session !== null) {
            $st->session->leftAt = $now;
            $st->session->serviceSeconds = $this->duration($st->session->seatedAt, $now);
            $st->session->setFlag('stale');
            $this->close($st, $r, $now);
        }
        $st->statusBeforeUnknown = TableStatus::Free;
        $st->status = TableStatus::Unknown;
        $st->statusSince = $now;
        $st->resetCounters();
        $r->event($this->event(EventType::TableUnknown, $now, $from, TableStatus::Unknown, ['reason' => 'stale_serving'], null, EventSource::System, session: FsmEvent::SESSION_CLOSED));
    }

    /** #10: the first trustworthy observation after `unknown`. */
    private function recover(TableFsmState $st, TransitionResult $r, Observation $o): void
    {
        $before = $st->statusBeforeUnknown;
        $restore = ($before !== null && in_array($before, self::OCCUPIED, true) && $st->session !== null) ? $before : ($before === TableStatus::Reserved ? TableStatus::Reserved : TableStatus::Free);

        $r->event($this->event(EventType::TableRecovered, $o->occurredAt, TableStatus::Unknown, $restore, [
            'previous_status' => $before?->value,
            'unknown_seconds' => $st->statusSince ? $this->duration($st->statusSince, $o->occurredAt) : null,
        ], $o, session: $st->session !== null ? FsmEvent::SESSION_CURRENT : FsmEvent::SESSION_NONE));

        $st->status = $restore;
        $st->statusSince = $o->occurredAt;
        $st->statusBeforeUnknown = null;
        $st->resetCounters();
    }

    // ------------------------------------------------------------------ manual actions (#11, #2, #7)

    /** #11: a person changes the status. The change is held for manual_hold_sec. */
    public function manual(TableFsmState $state, TableStatus $target, CarbonImmutable $now, VenueThresholds $t, ?int $userId = null, ?string $reason = null): TransitionResult
    {
        if (! in_array($target, [TableStatus::Free, TableStatus::Serving, TableStatus::Cleaning, TableStatus::Reserved], true)) {
            return TransitionResult::refused($state);
        }

        $st = clone $state;
        $r = new TransitionResult($st);
        $from = $st->status;
        $st->lockedUntil = $now->addSeconds($t->manualHold);

        if ($from === $target) {
            return $r; // only the hold is extended
        }

        $session = $st->session;
        switch ($target) {
            case TableStatus::Free:
            case TableStatus::Reserved:
                if ($session !== null) {
                    $this->manualClose($st, $r, $now, $from === TableStatus::Cleaning);
                }
                break;

            case TableStatus::Cleaning:
                if ($session !== null) {
                    $session->leftAt ??= $now;
                    $session->serviceSeconds ??= $this->duration($session->seatedAt, $session->leftAt);
                    $session->cleaningStartedAt = $now;
                    $session->dirty = true;
                    $this->finalizeGuests($st, $session);
                }
                break;

            case TableStatus::Serving:
                if ($session !== null && $from === TableStatus::Cleaning) { // new guests while the old session waits for cleaning
                    $this->manualClose($st, $r, $now, false);
                    $session = null;
                }
                if ($session !== null) {
                    $session->firstServiceAt ??= $now;
                    $session->waitSeconds ??= $this->duration($session->seatedAt, $session->firstServiceAt);
                    $session->waiterUserId ??= $userId;
                    $session->dirty = true;
                } else {
                    $new = new FsmSession($now, 'manual');
                    $new->firstServiceAt = $now;
                    $new->waitSeconds = 0;
                    $new->waiterUserId = $userId;
                    $new->setFlag('manual');
                    $st->session = $new;
                }
                break;

            default:
                break;
        }

        $st->status = $target;
        $st->statusSince = $now;
        $st->statusBeforeUnknown = null;
        $st->resetCounters();

        $ref = match (true) {
            $target === TableStatus::Serving && $st->session !== null => FsmEvent::SESSION_CURRENT,
            $r->closedSessions !== [] => FsmEvent::SESSION_CLOSED,
            $st->session !== null => FsmEvent::SESSION_CURRENT,
            default => FsmEvent::SESSION_NONE,
        };
        $r->event($this->event(EventType::TableStatusManual, $now, $from, $target, array_filter(['reason' => $reason], fn ($v) => $v !== null), null, EventSource::Manual, $userId, $ref));

        return $r;
    }

    /** Closes the open session on a manual change to free / reserved / (new session after) cleaning. */
    private function manualClose(TableFsmState $st, TransitionResult $r, CarbonImmutable $now, bool $fromCleaning): void
    {
        $session = $st->session;
        if ($session === null) {
            return;
        }
        if ($fromCleaning) { // the person confirms that the table has been cleaned
            $session->cleanedAt = $now;
            $session->cleaningSeconds = $session->cleaningStartedAt ? $this->duration($session->cleaningStartedAt, $now) : null;
            $session->turnoverSeconds = $session->leftAt ? $this->duration($session->leftAt, $now) : null;
        } else {
            $session->leftAt ??= $now;
            $session->serviceSeconds ??= $this->duration($session->seatedAt, $session->leftAt);
            if ($session->firstServiceAt === null) {
                $session->waitSeconds ??= $this->duration($session->seatedAt, $session->leftAt);
                $session->flags['never_served'] = true;
            }
            $this->finalizeGuests($st, $session);
        }
        $session->setFlag('manual');
        $this->close($st, $r, $now);
    }

    /** "Принял / Подошёл" in the app: seated|waiting -> serving at `now`. */
    public function serviceStarted(TableFsmState $state, CarbonImmutable $now, ?int $userId = null): TransitionResult
    {
        if (! in_array($state->status, [TableStatus::Seated, TableStatus::Waiting], true) || $state->session === null) {
            return TransitionResult::refused($state);
        }

        $st = clone $state;
        $r = new TransitionResult($st);
        $this->startService($st, $r, $now, EventSource::App, $userId);

        return $r;
    }

    /** "Убрано" in the app: cleaning -> free at `now`. */
    public function cleaned(TableFsmState $state, CarbonImmutable $now, ?int $userId = null): TransitionResult
    {
        if ($state->status !== TableStatus::Cleaning) {
            return TransitionResult::refused($state);
        }

        $st = clone $state;
        $r = new TransitionResult($st);
        $this->finishCleaning($st, $r, $now, $now, EventSource::App, $userId);

        return $r;
    }

    // ------------------------------------------------------------------ helpers

    private function trackStaff(TableFsmState $st, Observation $o): void
    {
        if ($o->staffCount >= 1) {
            $st->staffSince ??= $o->occurredAt;
        } else {
            $st->staffSince = null;
        }
    }

    /** Occupied statuses: remember when the guests disappeared, accumulate guest statistics. */
    private function trackOccupied(TableFsmState $st, Observation $o): void
    {
        $g = $o->guests();
        if ($g >= 1) {
            $st->emptySince = null;
            $st->lastGuestSeenAt = $o->occurredAt;
        } else {
            $st->emptySince ??= $o->occurredAt;
        }
        $this->accumulate($st, $g, $o->occurredAt);
        if ($st->session !== null) {
            $peak = (int) ($st->acc['peak'] ?? 0);
            if ($peak > $st->session->guestsPeak) {
                $st->session->guestsPeak = $peak;
                $st->session->dirty = true;
            }
        }
    }

    /**
     * Guest statistics for guests_peak / guests_avg: each observation's count is weighted by the time until the
     * next observation; time with no guests (the leave countdown) does not dilute the average.
     */
    private function accumulate(TableFsmState $st, int $guests, CarbonImmutable $at): void
    {
        $acc = $st->acc;
        if ($acc === null) {
            $st->acc = ['peak' => $guests, 'sum' => 0.0, 'span' => 0.0, 'last' => $guests, 'lastAt' => TableFsmState::iso($at) ?? ''];

            return;
        }

        $dt = max(0.0, ($at->getTimestampMs() - CarbonImmutable::parse($acc['lastAt'])->getTimestampMs()) / 1000);
        if ($acc['last'] > 0) {
            $acc['sum'] += $acc['last'] * $dt;
            $acc['span'] += $dt;
        }
        $acc['last'] = $guests;
        $acc['lastAt'] = TableFsmState::iso($at) ?? '';
        $acc['peak'] = max($acc['peak'], $guests);
        $st->acc = $acc;
    }

    private function finalizeGuests(TableFsmState $st, FsmSession $session): void
    {
        $acc = $st->acc;
        if ($acc === null) {
            return;
        }
        $session->guestsPeak = max($session->guestsPeak, (int) $acc['peak']);
        $session->guestsAvg = $acc['span'] > 0 ? round($acc['sum'] / $acc['span'], 1) : (float) $acc['peak'];
    }

    /** Milliseconds-exact elapsed seconds (float) between two instants. */
    private function elapsed(CarbonImmutable $to, CarbonImmutable $from): float
    {
        return ($to->getTimestampMs() - $from->getTimestampMs()) / 1000;
    }

    /** Whole seconds between two instants, NULL if negative (clock skew) or longer than a day (docs/06 section 3). */
    private function duration(CarbonImmutable $from, CarbonImmutable $to): ?int
    {
        $s = (int) round($this->elapsed($to, $from));

        return $s < 0 || $s > self::MAX_DURATION ? null : $s;
    }

    /** @param  array<string, mixed>  $payload */
    private function event(
        EventType $type,
        CarbonImmutable $at,
        ?TableStatus $from,
        ?TableStatus $to,
        array $payload = [],
        ?Observation $o = null,
        EventSource $source = EventSource::Ai,
        ?int $userId = null,
        string $session = FsmEvent::SESSION_CURRENT,
    ): FsmEvent {
        return new FsmEvent($type, $at, $from, $to, $payload, $source, $userId, $session, $o?->cameraId, $o?->confidence);
    }
}
