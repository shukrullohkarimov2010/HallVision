<?php

namespace App\Services\Tables;

use App\Enums\TableStatus;
use Carbon\CarbonImmutable;

/**
 * State of one table for the state machine: the visible status (kept in `tables`), the open session
 * (`table_sessions`) and the debounce counters (`tables.fsm_state`, docs/06 section 1).
 */
final class TableFsmState
{
    public TableStatus $status = TableStatus::Unknown;

    public ?CarbonImmutable $statusSince = null;

    public ?CarbonImmutable $lockedUntil = null;

    public ?FsmSession $session = null;

    // --- counters (docs/06: presence_since, empty_since, staff_since, tableware_false_since, ...)
    public ?CarbonImmutable $presenceSince = null;

    public ?CarbonImmutable $emptySince = null;

    public ?CarbonImmutable $staffSince = null;

    public ?CarbonImmutable $tablewareFalseSince = null;

    /** Set once staff has been in the ROI >= 10 s while cleaning (use_tableware=false); value = last time seen. */
    public ?CarbonImmutable $staffSeenInCleaningAt = null;

    /** First observation without staff after the staff visit while cleaning. */
    public ?CarbonImmutable $staffAbsentSince = null;

    public ?CarbonImmutable $lastObsAt = null;

    public ?CarbonImmutable $lastGuestSeenAt = null;

    public ?TableStatus $statusBeforeUnknown = null;

    /** @var array{peak: int, sum: float, span: float, last: int, lastAt: string}|null guest accumulator for peak / time-weighted average */
    public ?array $acc = null;

    public int $lateDropped = 0;

    /** How many observation uuids a table remembers for idempotent re-sends (docs/03: same uuid -> no duplicate). */
    public const RECENT_UUIDS = 128;

    /** @var list<string> uuids of the latest observations applied or dropped, newest last */
    public array $recentUuids = [];

    public function rememberUuid(?string $uuid): void
    {
        if ($uuid === null || in_array($uuid, $this->recentUuids, true)) {
            return;
        }
        $this->recentUuids[] = $uuid;
        if (count($this->recentUuids) > self::RECENT_UUIDS) {
            $this->recentUuids = array_slice($this->recentUuids, -self::RECENT_UUIDS);
        }
    }

    public function __clone()
    {
        if ($this->session !== null) {
            $this->session = clone $this->session;
        }
    }

    public function isLocked(CarbonImmutable $at): bool
    {
        return $this->lockedUntil !== null && $this->lockedUntil->gt($at);
    }

    public function resetCounters(): void
    {
        $this->presenceSince = null;
        $this->emptySince = null;
        $this->staffSince = null;
        $this->tablewareFalseSince = null;
        $this->staffSeenInCleaningAt = null;
        $this->staffAbsentSince = null;
        $this->acc = null;
    }

    /** JSON stored in `tables.fsm_state` (status, lock and session live in their own columns / rows). */
    /** @return array<string, mixed> */
    public function toCounters(): array
    {
        return [
            'presence_since' => self::iso($this->presenceSince),
            'empty_since' => self::iso($this->emptySince),
            'staff_since' => self::iso($this->staffSince),
            'tableware_false_since' => self::iso($this->tablewareFalseSince),
            'staff_seen_in_cleaning_at' => self::iso($this->staffSeenInCleaningAt),
            'staff_absent_since' => self::iso($this->staffAbsentSince),
            'last_obs_at' => self::iso($this->lastObsAt),
            'last_guest_seen_at' => self::iso($this->lastGuestSeenAt),
            'status_before_unknown' => $this->statusBeforeUnknown?->value,
            'acc' => $this->acc,
            'late_dropped' => $this->lateDropped,
            'recent_uuids' => $this->recentUuids,
        ];
    }

    /** @param  array<string, mixed>|null  $c */
    public static function fromCounters(?array $c): self
    {
        $s = new self;
        if (! $c) {
            return $s;
        }
        $s->presenceSince = self::parse($c['presence_since'] ?? null);
        $s->emptySince = self::parse($c['empty_since'] ?? null);
        $s->staffSince = self::parse($c['staff_since'] ?? null);
        $s->tablewareFalseSince = self::parse($c['tableware_false_since'] ?? null);
        $s->staffSeenInCleaningAt = self::parse($c['staff_seen_in_cleaning_at'] ?? null);
        $s->staffAbsentSince = self::parse($c['staff_absent_since'] ?? null);
        $s->lastObsAt = self::parse($c['last_obs_at'] ?? null);
        $s->lastGuestSeenAt = self::parse($c['last_guest_seen_at'] ?? null);
        $s->statusBeforeUnknown = isset($c['status_before_unknown']) ? TableStatus::tryFrom($c['status_before_unknown']) : null;
        $s->acc = $c['acc'] ?? null;
        $s->lateDropped = (int) ($c['late_dropped'] ?? 0);
        $s->recentUuids = array_values(array_filter((array) ($c['recent_uuids'] ?? []), 'is_string'));

        return $s;
    }

    public static function iso(?CarbonImmutable $d): ?string
    {
        return $d?->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    public static function parse(mixed $v): ?CarbonImmutable
    {
        return is_string($v) && $v !== '' ? CarbonImmutable::parse($v)->utc() : null;
    }
}
