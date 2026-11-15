<?php

namespace App\Services\Analytics;

use App\Models\CameraArea;
use App\Models\FlowCount;
use App\Models\Membership;
use App\Models\Table;
use App\Models\TableSession;
use App\Models\Venue;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Synthetic history for demos and load tests (`demo:history`, docs/08 section 2): closed sessions with waits of
 * 1-9 minutes (about 10 % above the threshold), peaks at 13:00 and 19:00, entrance/queue flow, followed by a rollup.
 * Generated sessions carry `flags.demo = true`, so a repeated run replaces them and never touches real data.
 */
final class DemoHistoryGenerator
{
    /** Relative arrival intensity by local hour; peaks at 13:00 and 19:00. */
    private const HOUR_WEIGHT = [10 => 2, 11 => 3, 12 => 6, 13 => 10, 14 => 7, 15 => 3, 16 => 3, 17 => 4, 18 => 7, 19 => 10, 20 => 8, 21 => 5, 22 => 2];

    /** guests => weight */
    private const GUESTS_WEIGHT = [1 => 8, 2 => 35, 3 => 15, 4 => 30, 5 => 7, 6 => 5];

    public function __construct(private readonly RollupService $rollup) {}

    /**
     * @return array{days: int, sessions: int, flow_rows: int}
     */
    public function generate(Venue $venue, int $days, int $seed = 42, ?CarbonImmutable $now = null): array
    {
        if ($days < 1 || $days > 366) {
            throw new InvalidArgumentException('days must be between 1 and 366');
        }
        $now ??= CarbonImmutable::now();

        return Tenant::runAs($venue->organization_id, function () use ($venue, $days, $seed, $now): array {
            $tables = Table::query()->where('venue_id', $venue->id)->where('is_active', true)->orderBy('id')->get(['id', 'seats']);
            if ($tables->isEmpty()) {
                throw new InvalidArgumentException('The venue has no active tables.');
            }
            $waiters = Membership::query()->where('role', 'waiter')
                ->where(fn ($q) => $q->whereNull('venue_id')->orWhere('venue_id', $venue->id))->pluck('user_id')->all();
            $camera = $venue->cameras()->orderBy('id')->first();
            $areas = $camera ? CameraArea::query()->where('camera_id', $camera->id)->whereIn('type', ['entrance_line', 'queue_area'])->pluck('id', 'type') : collect();

            $rng = new Randomizer(new Mt19937($seed));
            $tz = $venue->timezone ?: 'UTC';
            $today = $now->setTimezone($tz)->startOfDay();
            $first = $today->subDays($days);
            $last = $today->subDay();

            $this->purge($venue, $first->utc(), $today->utc());

            $sessionCount = 0;
            $flowCount = 0;
            for ($day = $first; $day->lte($last); $day = $day->addDay()) {
                [$sessions, $minutes] = $this->simulateDay($venue, $day, $tables->all(), $waiters, $rng);
                foreach (array_chunk($sessions, 200) as $chunk) {
                    TableSession::query()->insert($chunk);
                }
                $sessionCount += count($sessions);
                if ($camera !== null && $areas->isNotEmpty()) {
                    $flowCount += $this->writeFlow($venue, $camera->id, $areas->all(), $minutes);
                }
            }

            $this->rollup->rebuild($venue, $first->toDateString(), $last->toDateString(), $now);

            return ['days' => $days, 'sessions' => $sessionCount, 'flow_rows' => $flowCount];
        });
    }

    private function purge(Venue $venue, CarbonImmutable $from, CarbonImmutable $to): void
    {
        TableSession::query()->where('venue_id', $venue->id)->where('flags->demo', true)
            ->where('seated_at', '>=', $from)->where('seated_at', '<', $to)->delete();
        $areaIds = CameraArea::query()->whereHas('camera', fn ($q) => $q->where('venue_id', $venue->id))->pluck('id');
        FlowCount::query()->where('venue_id', $venue->id)->whereIn('area_id', $areaIds)
            ->where('bucket_start', '>=', $from)->where('bucket_start', '<', $to)->delete();
    }

    /**
     * @param  list<Table>  $tables
     * @param  list<int>  $waiters
     * @return array{0: list<array<string, mixed>>, 1: array<int, array{in: int, out: int, present: int, queue: int}>} sessions and per-minute (epoch minute) flow
     */
    private function simulateDay(Venue $venue, CarbonImmutable $day, array $tables, array $waiters, Randomizer $rng): array
    {
        $tz = $venue->timezone ?: 'UTC';
        [$open, $close] = $this->openingWindow($venue, $day);
        $arrivals = $this->arrivals($day, $open, $close, $rng->getInt(120, 260), $rng);

        $freeAt = array_fill_keys(array_map(fn ($t) => $t->id, $tables), $open->getTimestamp());
        $seatsOf = collect($tables)->mapWithKeys(fn ($t) => [$t->id => (int) $t->seats])->all();

        $sessions = [];
        $minutes = [];
        $bump = function (int $ts, string $key, int $by) use (&$minutes): void {
            $minutes[intdiv($ts, 60)][$key] = ($minutes[intdiv($ts, 60)][$key] ?? 0) + $by;
        };

        foreach ($arrivals as $arrival) {
            $guests = $this->weighted(self::GUESTS_WEIGHT, $rng);
            $bump($arrival, 'in', $guests);

            // the table that frees up first among the ones that fit the party (any table if none fits)
            $fit = array_keys(array_filter($seatsOf, fn ($s) => $s >= $guests)) ?: array_keys($seatsOf);
            usort($fit, fn ($a, $b) => [max($freeAt[$a], $arrival), $a] <=> [max($freeAt[$b], $arrival), $b]);
            $tableId = $fit[0];
            $seatedTs = max($freeAt[$tableId], $arrival);
            if ($seatedTs - $arrival > 15 * 60 || $seatedTs >= $close->getTimestamp() - 20 * 60) {
                continue; // the party gave up waiting / the kitchen is closing
            }
            for ($t = $arrival; $t < $seatedTs; $t += 60) {
                $bump($t, 'queue', $guests);
            }

            $exceeded = $rng->getInt(1, 100) <= 10;
            $wait = $exceeded ? $rng->getInt(301, 540) : $rng->getInt(60, 290);
            $peakFactor = (self::HOUR_WEIGHT[(int) CarbonImmutable::createFromTimestampUTC($seatedTs)->setTimezone($tz)->format('G')] ?? 1) / 10;
            $stay = (int) round($rng->getInt(25 * 60, 55 * 60) + $peakFactor * $rng->getInt(0, 15 * 60));
            $cleaning = $rng->getInt(120, 420);
            $leftTs = $seatedTs + $stay;
            $cleanedTs = $leftTs + $cleaning;
            $freeAt[$tableId] = $cleanedTs;

            for ($t = $seatedTs; $t < $leftTs; $t += 60) {
                $bump($t, 'present', $guests);
            }
            $bump($leftTs, 'out', $guests);

            $flags = ['demo' => true];
            if ($exceeded) {
                $flags['wait_exceeded'] = true;
            }
            if ($rng->getInt(1, 100) <= 2) {
                $flags['false_alarm'] = true;
            }
            $sessions[] = [
                'organization_id' => $venue->organization_id, 'venue_id' => $venue->id, 'table_id' => $tableId,
                'seated_at' => $this->utc($seatedTs), 'first_service_at' => $this->utc($seatedTs + $wait),
                'left_at' => $this->utc($leftTs), 'cleaning_started_at' => $this->utc($leftTs),
                'cleaned_at' => $this->utc($cleanedTs), 'closed_at' => $this->utc($cleanedTs),
                'guests_peak' => $guests, 'guests_avg' => $guests, 'wait_seconds' => $wait, 'service_seconds' => $stay,
                'cleaning_seconds' => $cleaning, 'turnover_seconds' => $cleaning,
                'waiter_user_id' => $waiters === [] ? null : $waiters[$rng->getInt(0, count($waiters) - 1)],
                'flags' => json_encode($flags), 'source' => 'ai',
                'created_at' => $this->utc($seatedTs), 'updated_at' => $this->utc($cleanedTs),
            ];
        }

        return [$sessions, $minutes];
    }

    /**
     * @param  array<string, int>  $areas  type => camera_areas.id
     * @param  array<int, array{in?: int, out?: int, present?: int, queue?: int}>  $minutes
     */
    private function writeFlow(Venue $venue, int $cameraId, array $areas, array $minutes): int
    {
        $rows = [];
        $now = now()->utc()->format('Y-m-d H:i:s');
        ksort($minutes);
        foreach ($minutes as $minute => $m) {
            $bucket = CarbonImmutable::createFromTimestampUTC($minute * 60)->format('Y-m-d H:i:s');
            $base = ['organization_id' => $venue->organization_id, 'venue_id' => $venue->id, 'camera_id' => $cameraId, 'bucket_start' => $bucket, 'created_at' => $now, 'updated_at' => $now];
            if (isset($areas['entrance_line'])) {
                $present = $m['present'] ?? 0;
                $rows[] = $base + ['area_id' => $areas['entrance_line'], 'in_count' => $m['in'] ?? 0, 'out_count' => $m['out'] ?? 0, 'present_avg' => $present, 'present_max' => $present, 'queue_avg' => null, 'queue_max' => null];
            }
            if (isset($areas['queue_area'])) {
                $queue = (int) ceil(($m['queue'] ?? 0) / 2.5);
                $rows[] = $base + ['area_id' => $areas['queue_area'], 'in_count' => 0, 'out_count' => 0, 'present_avg' => null, 'present_max' => null, 'queue_avg' => $queue, 'queue_max' => $queue];
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            FlowCount::query()->insert($chunk);
        }

        return count($rows);
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} opening and closing instants of the local day */
    private function openingWindow(Venue $venue, CarbonImmutable $day): array
    {
        $key = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'][$day->dayOfWeekIso - 1];
        $interval = $venue->working_hours[$key][0] ?? ['10:00', '23:00'];
        $tz = $venue->timezone ?: 'UTC';

        return [
            CarbonImmutable::parse($day->toDateString().' '.$interval[0], $tz)->utc(),
            CarbonImmutable::parse($day->toDateString().' '.$interval[1], $tz)->utc(),
        ];
    }

    /** @return list<int> sorted arrival instants (epoch seconds), distributed by the hourly intensity */
    private function arrivals(CarbonImmutable $day, CarbonImmutable $open, CarbonImmutable $close, int $count, Randomizer $rng): array
    {
        $midnight = $day->getTimestamp(); // local midnight of the day
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $ts = $midnight + $this->weighted(self::HOUR_WEIGHT, $rng) * 3600 + $rng->getInt(0, 3599);
            if ($ts >= $open->getTimestamp() && $ts < $close->getTimestamp() - 30 * 60) {
                $out[] = $ts;
            }
        }
        sort($out);

        return $out;
    }

    /**
     * @param  array<int, int>  $weights
     */
    private function weighted(array $weights, Randomizer $rng): int
    {
        $pick = $rng->getInt(1, array_sum($weights));
        foreach ($weights as $value => $w) {
            $pick -= $w;
            if ($pick <= 0) {
                return $value;
            }
        }

        return array_key_last($weights);
    }

    private function utc(int $ts): string
    {
        return gmdate('Y-m-d H:i:s', $ts);
    }
}
