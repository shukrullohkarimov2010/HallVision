<?php

namespace App\Services\Analytics;

use App\Enums\EventType;
use App\Models\CameraArea;
use App\Models\FlowCount;
use App\Models\Table;
use App\Models\TableEvent;
use App\Models\TableSession;
use App\Models\Venue;
use App\Support\Stats;
use App\Support\WorkingHours;
use Carbon\CarbonImmutable;

/**
 * In-memory snapshot of everything the rollup needs for a time range, and the metric formulas of docs/06 section 5.
 *
 * The state of the hall is reconstructed by minutes (no minute series is stored): a table is occupied in minute m
 * when a session covers it (`seated_at <= m < left_at`), minutes outside `working_hours` and minutes in the future are
 * excluded, a table in `unknown` is excluded from both the numerator and the denominator.
 * All instants are epoch seconds (UTC); the venue time zone only matters for working hours.
 *
 * @phpstan-type Row array{occupancy_avg: float, occupied_tables_avg: float, sessions_started: int, sessions_closed: int, guests_in: int, guests_present_max: int, wait_avg_sec: int|null, wait_p90_sec: int|null, wait_exceeded_count: int, turnover_avg_sec: int|null, cleaning_avg_sec: int|null, queue_max: int|null, false_alarm_count: int}
 */
final class RollupDataset
{
    /** @var array<int, array{zone: int|null, active: bool}> table id => zone and activity */
    private array $tables = [];

    /** @var list<array{table_id: int, seated: int, left: int|null, closed: int|null, wait: int|null, cleaning: int|null, turnover: int|null, guests: int, exceeded: bool, false_alarm: bool}> */
    private array $sessions = [];

    /** @var list<array{type: string, ts: int, in: int, queue_max: int|null}> */
    private array $flow = [];

    private bool $hasEntranceLine = false;

    /** @var list<int> zone ids present among active tables, plus 0 = whole venue */
    private array $zones = [0];

    /** @var array<int, list<int>> zone => occupied tables per minute */
    private array $occ = [];

    /** @var array<int, list<int>> zone => active, not unknown tables per minute */
    private array $act = [];

    /** @var array<int, list<int>> zone => guests (sum of guests_peak) of occupied tables per minute */
    private array $guests = [];

    /** @var list<bool> */
    private array $open = [];

    private int $m0;

    private int $count;

    private int $nowTs;

    private function __construct() {}

    /** Loads the range [start, end); `now` limits the "elapsed" part. Must run inside the venue's tenant context. */
    public static function load(Venue $venue, CarbonImmutable $start, CarbonImmutable $end, CarbonImmutable $now): self
    {
        $self = new self;
        $self->nowTs = $now->getTimestamp();
        $startTs = $start->getTimestamp();
        $endTs = $end->getTimestamp();
        $self->m0 = intdiv($startTs, 60);
        $self->count = max(0, intdiv($endTs + 59, 60) - $self->m0);

        foreach (Table::withTrashed()->where('venue_id', $venue->id)->get(['id', 'zone_id', 'is_active', 'deleted_at']) as $t) {
            $self->tables[$t->id] = ['zone' => $t->zone_id !== null ? (int) $t->zone_id : null, 'active' => $t->is_active && $t->deleted_at === null];
        }
        $zoneIds = collect($self->tables)->filter(fn ($t) => $t['active'] && $t['zone'] !== null)->pluck('zone')->unique()->sort()->values()->all();
        $self->zones = [0, ...array_map('intval', $zoneIds)];

        $self->loadSessions($venue, $start, $end);
        $unknown = $self->loadUnknownIntervals($venue, $start, $end);
        $self->loadFlow($venue, $start, $end);
        $self->buildMinutes($venue, $startTs, $endTs, $unknown);

        return $self;
    }

    /** @return list<int> zone ids to roll up; 0 is the whole venue */
    public function zones(): array
    {
        return $this->zones;
    }

    /**
     * Metrics of the window [ws, we) (epoch seconds) for a zone (0 = whole venue).
     *
     * @return array{row: Row, has_data: bool}
     */
    public function window(int $zone, int $ws, int $we): array
    {
        $i0 = max(0, intdiv($ws + 59, 60) - $this->m0);
        $i1 = min($this->count, intdiv($we + 59, 60) - $this->m0);

        $considered = 0;
        $ratioSum = 0.0;
        $occSum = 0;
        $guestsMax = 0;
        for ($i = $i0; $i < $i1; $i++) {
            if (($this->m0 + $i) * 60 >= $this->nowTs) {
                break; // the rest is the future
            }
            $guestsMax = max($guestsMax, $this->guests[$zone][$i]);
            $act = $this->act[$zone][$i];
            if ($this->open[$i] && $act > 0) {
                $considered++;
                $ratioSum += $this->occ[$zone][$i] / $act;
                $occSum += $this->occ[$zone][$i];
            }
        }

        $started = [];
        $closed = [];
        foreach ($this->sessions as $s) {
            if ($zone !== 0 && ($this->tables[$s['table_id']]['zone'] ?? null) !== $zone) {
                continue;
            }
            if ($s['seated'] >= $ws && $s['seated'] < $we) {
                $started[] = $s;
            }
            if ($s['closed'] !== null && $s['closed'] >= $ws && $s['closed'] < $we) {
                $closed[] = $s;
            }
        }

        $waits = array_values(array_filter(array_column($started, 'wait'), fn ($v) => $v !== null));
        $turnovers = array_values(array_filter(array_column($closed, 'turnover'), fn ($v) => $v !== null));
        $cleanings = array_values(array_filter(array_column($closed, 'cleaning'), fn ($v) => $v !== null));

        $flowRows = array_filter($this->flow, fn ($f) => $f['ts'] >= $ws && $f['ts'] < $we);
        $queueMax = null;
        $entranceIn = 0;
        if ($zone === 0) {
            foreach ($flowRows as $f) {
                if ($f['type'] === 'queue_area' && $f['queue_max'] !== null) {
                    $queueMax = max($queueMax ?? 0, $f['queue_max']);
                }
                if ($f['type'] === 'entrance_line') {
                    $entranceIn += $f['in'];
                }
            }
        }
        $guestsIn = $zone === 0 && $this->hasEntranceLine ? $entranceIn : array_sum(array_column($started, 'guests'));

        $round = fn (?float $v): ?int => $v === null ? null : (int) round($v);
        $row = [
            'occupancy_avg' => $considered > 0 ? round($ratioSum / $considered, 4) : 0.0,
            'occupied_tables_avg' => $considered > 0 ? round($occSum / $considered, 2) : 0.0,
            'sessions_started' => count($started),
            'sessions_closed' => count($closed),
            'guests_in' => (int) $guestsIn,
            'guests_present_max' => $guestsMax,
            'wait_avg_sec' => $round(Stats::mean($waits)),
            'wait_p90_sec' => $round(Stats::percentile($waits, 0.9)),
            'wait_exceeded_count' => count(array_filter($started, fn ($s) => $s['exceeded'])),
            'turnover_avg_sec' => $round(Stats::mean($turnovers)),
            'cleaning_avg_sec' => $round(Stats::mean($cleanings)),
            'queue_max' => $queueMax,
            'false_alarm_count' => count(array_filter($started, fn ($s) => $s['false_alarm'])),
        ];

        $hasData = $considered > 0 || $started !== [] || $closed !== [] || $flowRows !== [];

        return ['row' => $row, 'has_data' => $hasData];
    }

    private function loadSessions(Venue $venue, CarbonImmutable $start, CarbonImmutable $end): void
    {
        $rows = TableSession::query()
            ->where('venue_id', $venue->id)
            ->where('seated_at', '<', $end)
            ->where(fn ($q) => $q->whereNull('closed_at')->orWhere('closed_at', '>=', $start)->orWhere('left_at', '>=', $start))
            ->get(['table_id', 'seated_at', 'left_at', 'closed_at', 'wait_seconds', 'cleaning_seconds', 'turnover_seconds', 'guests_peak', 'flags']);

        foreach ($rows as $s) {
            $flags = (array) $s->flags;
            $this->sessions[] = [
                'table_id' => (int) $s->table_id,
                'seated' => $s->seated_at->getTimestamp(),
                'left' => $s->left_at?->getTimestamp(),
                'closed' => $s->closed_at?->getTimestamp(),
                'wait' => $s->wait_seconds,
                'cleaning' => $s->cleaning_seconds,
                'turnover' => $s->turnover_seconds,
                'guests' => (int) $s->guests_peak,
                'exceeded' => (bool) ($flags['wait_exceeded'] ?? false),
                'false_alarm' => (bool) ($flags['false_alarm'] ?? false),
            ];
        }
    }

    /**
     * `table.unknown` -> `table.recovered` spans per table inside [start, end).
     *
     * @return array<int, list<array{0: int, 1: int}>> table id => intervals
     */
    private function loadUnknownIntervals(Venue $venue, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $types = [EventType::TableUnknown->value, EventType::TableRecovered->value];
        $startTs = $start->getTimestamp();
        $endTs = $end->getTimestamp();

        $events = [];
        // state at the start of the range: the latest unknown/recovered event of every table before it
        $latest = TableEvent::query()->where('venue_id', $venue->id)->whereIn('type', $types)->whereNotNull('table_id')
            ->where('occurred_at', '<', $start)->selectRaw('table_id, max(occurred_at) as at')->groupBy('table_id')->get();
        foreach ($latest as $l) {
            $e = TableEvent::query()->where('venue_id', $venue->id)->where('table_id', $l->getAttribute('table_id'))->whereIn('type', $types)
                ->where('occurred_at', $l->getAttribute('at'))->orderByDesc('id')->first(['table_id', 'type', 'occurred_at']);
            if ($e !== null) {
                $events[(int) $e->table_id][] = [$startTs, $e->type->value]; // as if it happened at the range start
            }
        }
        $inside = TableEvent::query()->where('venue_id', $venue->id)->whereIn('type', $types)->whereNotNull('table_id')
            ->where('occurred_at', '>=', $start)->where('occurred_at', '<', $end)->orderBy('occurred_at')->orderBy('id')
            ->get(['table_id', 'type', 'occurred_at']);
        foreach ($inside as $e) {
            $events[(int) $e->table_id][] = [$e->occurred_at->getTimestamp(), $e->type->value];
        }

        $result = [];
        foreach ($events as $tableId => $list) {
            $from = null;
            foreach ($list as [$ts, $type]) {
                if ($type === EventType::TableUnknown->value) {
                    $from ??= $ts;
                } elseif ($from !== null) {
                    $result[$tableId][] = [$from, $ts];
                    $from = null;
                }
            }
            if ($from !== null) {
                $result[$tableId][] = [$from, $endTs];
            }
        }

        return $result;
    }

    private function loadFlow(Venue $venue, CarbonImmutable $start, CarbonImmutable $end): void
    {
        $areas = CameraArea::query()->whereHas('camera', fn ($q) => $q->where('venue_id', $venue->id))->pluck('type', 'id');
        $this->hasEntranceLine = $areas->contains('entrance_line');

        $rows = FlowCount::query()->where('venue_id', $venue->id)
            ->where('bucket_start', '>=', $start)->where('bucket_start', '<', $end)
            ->whereNotNull('area_id')
            ->get(['area_id', 'bucket_start', 'in_count', 'queue_max']);
        foreach ($rows as $r) {
            $type = $areas[$r->area_id] ?? null;
            if ($type === 'entrance_line' || $type === 'queue_area') {
                $this->flow[] = ['type' => $type, 'ts' => $r->bucket_start->getTimestamp(), 'in' => (int) $r->in_count, 'queue_max' => $r->queue_max !== null ? (int) $r->queue_max : null];
            }
        }
    }

    /** @param  array<int, list<array{0: int, 1: int}>>  $unknown */
    private function buildMinutes(Venue $venue, int $startTs, int $endTs, array $unknown): void
    {
        $tz = $venue->timezone ?: 'UTC';
        $hours = $venue->working_hours;
        for ($i = 0; $i < $this->count; $i++) {
            $this->open[$i] = WorkingHours::isOpen($hours, $tz, CarbonImmutable::createFromTimestampUTC(($this->m0 + $i) * 60));
        }

        $diffOcc = $diffAct = $diffGuests = [];
        foreach ($this->zones as $z) {
            $diffOcc[$z] = $diffAct[$z] = $diffGuests[$z] = array_fill(0, $this->count + 1, 0);
        }

        $sessionsByTable = [];
        foreach ($this->sessions as $s) {
            $sessionsByTable[$s['table_id']][] = $s;
        }

        foreach ($this->tables as $tableId => $t) {
            if (! $t['active']) {
                continue;
            }
            $zones = $t['zone'] !== null ? [0, $t['zone']] : [0];
            $cuts = $unknown[$tableId] ?? [];

            $known = self::subtract([[$startTs, $endTs]], $cuts);
            $occupied = [];
            foreach ($sessionsByTable[$tableId] ?? [] as $s) {
                $until = $s['left'] ?? $s['closed'] ?? $endTs;
                $a = max($s['seated'], $startTs);
                $b = min($until, $endTs);
                if ($b > $a) {
                    foreach (self::subtract([[$a, $b]], $cuts) as $iv) {
                        $occupied[] = [$iv[0], $iv[1], $s['guests']];
                    }
                }
            }

            foreach ($zones as $z) {
                foreach ($known as [$a, $b]) {
                    $this->addRange($diffAct[$z], $a, $b, 1);
                }
                foreach ($occupied as [$a, $b, $g]) {
                    $this->addRange($diffOcc[$z], $a, $b, 1);
                    $this->addRange($diffGuests[$z], $a, $b, $g);
                }
            }
        }

        foreach ($this->zones as $z) {
            $this->occ[$z] = self::prefix($diffOcc[$z], $this->count);
            $this->act[$z] = self::prefix($diffAct[$z], $this->count);
            $this->guests[$z] = self::prefix($diffGuests[$z], $this->count);
        }
    }

    /**
     * Adds `w` to every sampled minute m (minute start) with a <= m < b.
     *
     * @param  array<int, int>  $diff
     */
    private function addRange(array &$diff, int $a, int $b, int $w): void
    {
        $first = max(0, intdiv($a + 59, 60) - $this->m0);
        $last = min($this->count, intdiv($b + 59, 60) - $this->m0); // exclusive
        if ($last > $first) {
            $diff[$first] += $w;
            $diff[$last] -= $w;
        }
    }

    /**
     * @param  array<int, int>  $diff
     * @return list<int>
     */
    private static function prefix(array $diff, int $count): array
    {
        $out = [];
        $run = 0;
        for ($i = 0; $i < $count; $i++) {
            $run += $diff[$i];
            $out[] = $run;
        }

        return $out;
    }

    /**
     * Interval difference: parts of $intervals not covered by $cuts.
     *
     * @param  list<array{0: int, 1: int}>  $intervals
     * @param  list<array{0: int, 1: int}>  $cuts
     * @return list<array{0: int, 1: int}>
     */
    private static function subtract(array $intervals, array $cuts): array
    {
        foreach ($cuts as [$ca, $cb]) {
            $next = [];
            foreach ($intervals as [$a, $b]) {
                if ($cb <= $a || $ca >= $b) {
                    $next[] = [$a, $b];

                    continue;
                }
                if ($ca > $a) {
                    $next[] = [$a, $ca];
                }
                if ($cb < $b) {
                    $next[] = [$cb, $b];
                }
            }
            $intervals = $next;
        }

        return $intervals;
    }
}
