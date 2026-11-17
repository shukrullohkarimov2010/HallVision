<?php

namespace App\Services\Tables;

use App\Events\TableTransitioned;
use App\Models\Table;
use App\Models\TableEvent;
use App\Models\TableSession;
use App\Models\Venue;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Closure;
use Generator;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * Loads the state of a table, runs the pure TableStateMachine and writes the outcome in one transaction:
 * `tables` (status, hold, counters), `table_sessions` and `table_events`. The table row is locked FOR UPDATE, so
 * all changes of one table are serialized (docs/06 section 1; a row lock instead of Cache::lock("fsm:{id}")).
 */
final class ObservationProcessor
{
    /** Observations older than this (relative to now) are history: they change state but raise no alerts. */
    public const LIVE_WINDOW_SECONDS = 120;

    public function __construct(private readonly TableStateMachine $fsm) {}

    /**
     * Applies observations of one table in time order. Returns counts; `skipped` is set when the table is gone/inactive.
     *
     * @param  list<Observation>  $observations
     * @return array{applied: int, dropped: int, skipped: string|null}
     */
    public function processBatch(int $tableId, array $observations, ?CarbonImmutable $now = null, ?int $organizationId = null, ?Venue $venue = null): array
    {
        $now ??= CarbonImmutable::now();
        usort($observations, fn (Observation $a, Observation $b) => $a->occurredAt <=> $b->occurredAt);

        $stats = ['applied' => 0, 'dropped' => 0];

        // A generator: each step is persisted before the next one is computed, so the session ids assigned while
        // saving are visible to the following steps (they clone the state).
        $out = $this->run($tableId, function (TableFsmState $state, VenueThresholds $th) use ($observations, $now, &$stats): Generator {
            foreach ($observations as $obs) {
                $result = $this->fsm->apply($state, $obs, $th);
                $state = $result->state;
                $state->rememberUuid($obs->uuid); // a re-sent uuid is then answered as a duplicate
                $result->dropped ? $stats['dropped']++ : $stats['applied']++;

                yield [$result, $now->diffInSeconds($obs->occurredAt, true) <= self::LIVE_WINDOW_SECONDS];
            }
        }, requireActive: true, organizationId: $organizationId, venue: $venue);

        return $out === null ? ['applied' => 0, 'dropped' => 0, 'skipped' => 'unavailable'] : $stats + ['skipped' => null];
    }

    /** Clock-driven transitions for one table (#3, #9, #12); used by `tables:tick`. */
    public function tick(int $tableId, bool $cameraOffline = false, ?CarbonImmutable $now = null): ?Table
    {
        $now ??= CarbonImmutable::now();

        return $this->run($tableId, fn (TableFsmState $state, VenueThresholds $th): array => [[$this->fsm->tick($state, $now, $th, $cameraOffline), true]], requireActive: true);
    }

    /**
     * Generic transactional step for callers with their own transition (manual status, app actions).
     * `$step` receives the state and thresholds and returns `[TransitionResult, bool $live]` pairs (a list or a
     * generator; a generator lets later steps see the session ids assigned when earlier steps were saved).
     * `$organizationId` and `$venue` are optional hints from callers that already loaded them (the batch job loads them
     * once for all tables of a batch instead of one lookup per table); a venue that does not match the table is ignored.
     *
     * @param  Closure(TableFsmState, VenueThresholds): iterable<array{0: TransitionResult, 1: bool}>  $step
     * @return Table|null the refreshed table, or null if it does not exist (or is inactive and `$requireActive`)
     */
    public function run(int $tableId, Closure $step, bool $requireActive = false, ?int $organizationId = null, ?Venue $venue = null): ?Table
    {
        $orgId = $organizationId ?? Tenant::withoutScope(fn () => Table::withTrashed()->whereKey($tableId)->value('organization_id'));
        if ($orgId === null) {
            return null;
        }

        $committed = [];
        $table = Tenant::runAs((int) $orgId, function () use ($tableId, $step, $requireActive, $venue, &$committed): ?Table {
            return DB::transaction(function () use ($tableId, $step, $requireActive, $venue, &$committed): ?Table {
                $table = Table::query()->whereKey($tableId)->lockForUpdate()->first();
                if ($table === null || ($requireActive && ! $table->is_active)) {
                    return null;
                }
                $own = $venue !== null && $venue->id === $table->venue_id && $venue->organization_id === $table->organization_id
                    ? $venue
                    : Venue::query()->findOrFail($table->venue_id);
                $th = VenueThresholds::fromVenue($own);
                $state = $this->load($table);

                foreach ($step($state, $th) as [$result, $live]) {
                    if (! $result->applied && ! $result->dropped) {
                        continue; // refused action: nothing to persist
                    }
                    $ids = $this->persistStep($table, $result);
                    $state = $result->state;
                    if ($ids !== []) {
                        $committed[] = [$ids, $live];
                    }
                }

                $this->save($table, $state);

                return $table;
            }, 3);
        });

        foreach ($committed as [$ids, $live]) {
            if ($table !== null) {
                TableTransitioned::dispatch($table->organization_id, $table->venue_id, $table->id, $ids, $live);
            }
        }

        return $table;
    }

    /** Builds the machine state from the `tables` row, its open session and the counters column. */
    public function load(Table $table): TableFsmState
    {
        $state = TableFsmState::fromCounters($table->fsm_state);
        $state->status = $table->status;
        $state->statusSince = $table->status_since ? CarbonImmutable::instance($table->status_since)->utc() : null;
        $state->lockedUntil = $table->status_locked_until ? CarbonImmutable::instance($table->status_locked_until)->utc() : null;

        if ($table->current_session_id !== null) {
            $row = TableSession::query()->whereKey($table->current_session_id)->whereNull('closed_at')->first();
            $state->session = $row ? $this->toFsmSession($row) : null;
        }

        return $state;
    }

    private function toFsmSession(TableSession $row): FsmSession
    {
        $c = fn ($v) => $v ? CarbonImmutable::instance($v)->utc() : null;
        $s = new FsmSession($c($row->seated_at), $row->source);
        $s->id = $row->id;
        $s->firstServiceAt = $c($row->first_service_at);
        $s->leftAt = $c($row->left_at);
        $s->cleaningStartedAt = $c($row->cleaning_started_at);
        $s->cleanedAt = $c($row->cleaned_at);
        $s->closedAt = $c($row->closed_at);
        $s->guestsPeak = (int) $row->guests_peak;
        $s->guestsAvg = $row->guests_avg;
        $s->waitSeconds = $row->wait_seconds;
        $s->serviceSeconds = $row->service_seconds;
        $s->cleaningSeconds = $row->cleaning_seconds;
        $s->turnoverSeconds = $row->turnover_seconds;
        $s->waiterUserId = $row->waiter_user_id;
        $s->flags = $row->flags ?? [];
        $s->dirty = false;

        return $s;
    }

    /**
     * Writes sessions and events of one step. Closed sessions go first: only one session per table may be open.
     *
     * @return list<int> ids of events created by this step
     */
    private function persistStep(Table $table, TransitionResult $result): array
    {
        $lastClosedId = null;
        foreach ($result->closedSessions as $closed) {
            $lastClosedId = $this->writeSession($table, $closed);
        }

        $current = $result->state->session;
        if ($current !== null && ($current->id === null || $current->dirty)) {
            $this->writeSession($table, $current);
        }

        $created = [];
        foreach ($result->events as $e) {
            $sessionId = match ($e->session) {
                FsmEvent::SESSION_CURRENT => $current?->id,
                FsmEvent::SESSION_CLOSED => $lastClosedId,
                default => null,
            };
            $event = TableEvent::query()->firstOrCreate(
                ['uuid' => $this->eventUuid($table->id, $e, $sessionId)],
                [
                    'organization_id' => $table->organization_id,
                    'venue_id' => $table->venue_id,
                    'table_id' => $table->id,
                    'camera_id' => $e->cameraId,
                    'session_id' => $sessionId,
                    'type' => $e->type,
                    'from_status' => $e->from?->value,
                    'to_status' => $e->to?->value,
                    'confidence' => $e->confidence,
                    'source' => $e->source,
                    'user_id' => $e->userId,
                    'occurred_at' => $e->occurredAt,
                    'payload' => $e->payload,
                ],
            );
            if ($event->wasRecentlyCreated) {
                $created[] = $event->id;
            }
        }

        return $created;
    }

    private function writeSession(Table $table, FsmSession $s): int
    {
        $attrs = [
            'first_service_at' => $s->firstServiceAt,
            'left_at' => $s->leftAt,
            'cleaning_started_at' => $s->cleaningStartedAt,
            'cleaned_at' => $s->cleanedAt,
            'closed_at' => $s->closedAt,
            'guests_peak' => $s->guestsPeak,
            'guests_avg' => $s->guestsAvg,
            'wait_seconds' => $s->waitSeconds,
            'service_seconds' => $s->serviceSeconds,
            'cleaning_seconds' => $s->cleaningSeconds,
            'turnover_seconds' => $s->turnoverSeconds,
            'waiter_user_id' => $s->waiterUserId,
            'source' => $s->source,
        ];

        $attrs['flags'] = $s->flags;

        if ($s->id === null) {
            $row = TableSession::query()->create($attrs + [
                'organization_id' => $table->organization_id,
                'venue_id' => $table->venue_id,
                'table_id' => $table->id,
                'seated_at' => $s->seatedAt,
            ]);
            $s->id = $row->id;
        } else {
            TableSession::query()->findOrFail($s->id)->forceFill($attrs)->save();
        }
        $s->dirty = false;

        return $s->id;
    }

    private function save(Table $table, TableFsmState $state): void
    {
        $table->forceFill([
            'status' => $state->status,
            'status_since' => $state->statusSince,
            'status_locked_until' => $state->lockedUntil,
            'current_session_id' => $state->session?->id,
            'fsm_state' => $state->toCounters(),
        ])->save();
    }

    /** Same transition at the same moment always gets the same uuid, so replays cannot duplicate events. */
    private function eventUuid(int $tableId, FsmEvent $e, ?int $sessionId): string
    {
        $key = implode('|', ['hv', $tableId, $e->type->value, $e->occurredAt->getTimestampMs(), $e->to?->value, $e->source->value, $sessionId]);

        return Uuid::uuid5(Uuid::NAMESPACE_URL, $key)->toString();
    }
}
