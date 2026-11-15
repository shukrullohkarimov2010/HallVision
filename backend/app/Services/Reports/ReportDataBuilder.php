<?php

namespace App\Services\Reports;

use App\Models\MetricsDaily;
use App\Models\MetricsHourly;
use App\Models\Table;
use App\Models\TableSession;
use App\Models\Venue;
use App\Support\Stats;
use App\Support\Tenant;
use Carbon\CarbonImmutable;

/**
 * Aggregates of a period for `POST /reports/generate` (docs/06 section 7, ai-service/README.md): metrics, the change
 * against the previous period of the same length, hours and tables with the biggest problems and anomalies
 * (|z| >= 2 of the hourly load/wait against the 28 days before the period). Only aggregates and table numbers leave
 * the backend: no video, no personal data, no venue name.
 *
 * @phpstan-type Metrics array{occupancy_pct: float|null, wait_avg_min: float|null, wait_p90_min: float|null, wait_exceeded_count: int, sessions_started: int, sessions_closed: int, guests_in: int|null}
 */
final class ReportDataBuilder
{
    public const BASELINE_DAYS = 28;

    /** Minimum number of baseline hours for a z-score to mean something. */
    public const BASELINE_MIN_POINTS = 24;

    public const Z_THRESHOLD = 2.0;

    public const MAX_ANOMALIES = 5;

    public const MAX_PROBLEM_TABLES = 5;

    /**
     * @param  CarbonImmutable  $start  first local date of the period (local midnight)
     * @param  CarbonImmutable  $end  last local date of the period (inclusive, local midnight)
     * @return array<string, mixed>
     */
    public function build(Venue $venue, string $periodType, CarbonImmutable $start, CarbonImmutable $end, string $language): array
    {
        return Tenant::runAs($venue->organization_id, function () use ($venue, $periodType, $start, $end, $language): array {
            $tz = $venue->timezone ?: 'UTC';
            $days = (int) $start->diffInDays($end) + 1;
            $current = $this->metrics($venue, $start, $end);
            $previous = $this->metrics($venue, $start->subDays($days), $start->subDay());

            $comparison = [
                'occupancy_change_pct' => $this->change($current['occupancy_pct'], $previous['occupancy_pct']),
                'wait_avg_change_pct' => $this->change($current['wait_avg_min'], $previous['wait_avg_min']),
                'wait_exceeded_change_pct' => $previous['sessions_started'] > 0 ? $this->change((float) $current['wait_exceeded_count'], (float) $previous['wait_exceeded_count']) : null,
                'guests_in_change_pct' => $this->change($current['guests_in'] === null ? null : (float) $current['guests_in'], $previous['guests_in'] === null ? null : (float) $previous['guests_in']),
            ];

            return [
                'language' => $language,
                'period_type' => $periodType,
                'period_start' => $start->toDateString(),
                'period_end' => $end->toDateString(),
                'metrics' => [
                    'occupancy_pct' => $this->round($current['occupancy_pct']),
                    'wait_avg_min' => $this->round($current['wait_avg_min']),
                    'wait_p90_min' => $this->round($current['wait_p90_min']),
                    'wait_exceeded_count' => $current['wait_exceeded_count'],
                    'sessions_closed' => $current['sessions_closed'],
                    'guests_in' => $current['guests_in'],
                ],
                'comparison' => array_filter($comparison, fn ($v) => $v !== null) === [] ? null : $comparison,
                'problem_hours' => $this->problemHours($venue, $start, $end, $tz),
                'problem_tables' => $this->problemTables($venue, $start, $end),
                'anomalies' => $this->anomalies($venue, $start, $end, $tz),
            ];
        });
    }

    /** True when the period has at least one session or a rollup row (the scheduled job skips empty periods). */
    public function hasData(Venue $venue, CarbonImmutable $start, CarbonImmutable $end): bool
    {
        return Tenant::runAs($venue->organization_id, function () use ($venue, $start, $end): bool {
            $m = $this->metrics($venue, $start, $end);

            return $m['sessions_started'] > 0 || $m['sessions_closed'] > 0 || $m['occupancy_pct'] !== null;
        });
    }

    /** @return Metrics */
    private function metrics(Venue $venue, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $daily = MetricsDaily::query()->where('venue_id', $venue->id)->where('zone_id', 0)
            ->where('bucket_date', '>=', $start->toDateString())->where('bucket_date', '<=', $end->toDateString())
            ->get(['occupancy_avg', 'guests_in']);
        $from = $start->utc();
        $to = $end->addDay()->startOfDay()->utc();

        $seated = TableSession::query()->where('venue_id', $venue->id)->where('seated_at', '>=', $from)->where('seated_at', '<', $to)->get(['wait_seconds', 'flags']);
        $waits = $seated->pluck('wait_seconds')->filter(fn ($v) => $v !== null)->map(fn ($v) => (int) $v)->values()->all();
        $avg = Stats::mean($waits);
        $p90 = Stats::percentile($waits, 0.9);

        return [
            'occupancy_pct' => $daily->isEmpty() ? null : (float) $daily->avg('occupancy_avg') * 100,
            'wait_avg_min' => $avg === null ? null : $avg / 60,
            'wait_p90_min' => $p90 === null ? null : $p90 / 60,
            'wait_exceeded_count' => $seated->filter(fn ($s) => (bool) (((array) $s->flags)['wait_exceeded'] ?? false))->count(),
            'sessions_started' => $seated->count(),
            'sessions_closed' => TableSession::query()->where('venue_id', $venue->id)->where('closed_at', '>=', $from)->where('closed_at', '<', $to)->count(),
            'guests_in' => $daily->isEmpty() ? null : (int) $daily->sum('guests_in'),
        ];
    }

    /** Percent change, one decimal; null when there is nothing to compare with. */
    private function change(?float $current, ?float $previous): ?float
    {
        if ($current === null || $previous === null || abs($previous) < 1e-9) {
            return null;
        }

        return round(($current - $previous) / $previous * 100, 1);
    }

    private function round(?float $v): ?float
    {
        return $v === null ? null : round($v, 1);
    }

    /** @return list<array{hour: int, wait_exceeded_count: int}> */
    private function problemHours(Venue $venue, CarbonImmutable $start, CarbonImmutable $end, string $tz): array
    {
        $byHour = [];
        $rows = MetricsHourly::query()->where('venue_id', $venue->id)->where('zone_id', 0)->where('wait_exceeded_count', '>', 0)
            ->where('bucket_start', '>=', $start->utc())->where('bucket_start', '<', $end->addDay()->startOfDay()->utc())
            ->get(['bucket_start', 'wait_exceeded_count']);
        foreach ($rows as $r) {
            $hour = (int) $r->bucket_start->toImmutable()->setTimezone($tz)->format('G');
            $byHour[$hour] = ($byHour[$hour] ?? 0) + (int) $r->getAttribute('wait_exceeded_count');
        }
        arsort($byHour);
        $out = [];
        foreach ($byHour as $hour => $count) {
            $out[] = ['hour' => $hour, 'wait_exceeded_count' => $count];
        }
        usort($out, fn ($a, $b) => [-$a['wait_exceeded_count'], $a['hour']] <=> [-$b['wait_exceeded_count'], $b['hour']]);

        return $out;
    }

    /** @return list<array{number: string, wait_max_min: float}> */
    private function problemTables(Venue $venue, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $max = [];
        $rows = TableSession::query()->where('venue_id', $venue->id)->whereNotNull('wait_seconds')
            ->where('seated_at', '>=', $start->utc())->where('seated_at', '<', $end->addDay()->startOfDay()->utc())
            ->get(['table_id', 'wait_seconds']);
        foreach ($rows as $r) {
            $max[$r->table_id] = max($max[$r->table_id] ?? 0, (int) $r->wait_seconds);
        }
        $numbers = Table::withTrashed()->where('venue_id', $venue->id)->whereIn('id', array_keys($max))->pluck('number', 'id');

        $out = [];
        foreach ($max as $tableId => $seconds) {
            if ($seconds > 0 && isset($numbers[$tableId])) {
                $out[] = ['number' => (string) $numbers[$tableId], 'wait_max_min' => round($seconds / 60, 1)];
            }
        }
        usort($out, fn ($a, $b) => [-$a['wait_max_min'], $a['number']] <=> [-$b['wait_max_min'], $b['number']]);

        return array_slice($out, 0, self::MAX_PROBLEM_TABLES);
    }

    /** @return list<array{metric: string, label: string, z: float}> */
    private function anomalies(Venue $venue, CarbonImmutable $start, CarbonImmutable $end, string $tz): array
    {
        $base = MetricsHourly::query()->where('venue_id', $venue->id)->where('zone_id', 0)
            ->where('bucket_start', '>=', $start->subDays(self::BASELINE_DAYS)->utc())->where('bucket_start', '<', $start->utc())
            ->get(['occupancy_avg', 'wait_avg_sec']);
        $now = MetricsHourly::query()->where('venue_id', $venue->id)->where('zone_id', 0)
            ->where('bucket_start', '>=', $start->utc())->where('bucket_start', '<', $end->addDay()->startOfDay()->utc())
            ->orderBy('bucket_start')->get(['bucket_start', 'occupancy_avg', 'wait_avg_sec', 'sessions_started']);

        $series = [
            'occupancy' => [
                array_map(fn ($v) => (float) $v, $base->pluck('occupancy_avg')->all()),
                $now->map(fn ($r) => [$r->bucket_start, (float) $r->getAttribute('occupancy_avg')])->all(),
            ],
            'wait' => [
                array_map(fn ($v) => (float) $v, $base->pluck('wait_avg_sec')->filter(fn ($v) => $v !== null)->values()->all()),
                $now->filter(fn ($r) => $r->getAttribute('wait_avg_sec') !== null && (int) $r->getAttribute('sessions_started') > 0)
                    ->map(fn ($r) => [$r->bucket_start, (float) $r->getAttribute('wait_avg_sec')])->values()->all(),
            ],
        ];

        $found = [];
        foreach ($series as $metric => [$baseline, $points]) {
            if (count($baseline) < self::BASELINE_MIN_POINTS) {
                continue;
            }
            $mean = array_sum($baseline) / count($baseline);
            $std = sqrt(array_sum(array_map(fn (float $v) => ($v - $mean) ** 2, $baseline)) / count($baseline));
            if ($std < 1e-9) {
                continue;
            }
            foreach ($points as [$bucket, $value]) {
                $z = ($value - $mean) / $std;
                if (abs($z) >= self::Z_THRESHOLD) {
                    $found[] = ['metric' => $metric, 'label' => $bucket->toImmutable()->setTimezone($tz)->format('Y-m-d H:00'), 'z' => round($z, 1)];
                }
            }
        }
        usort($found, fn ($a, $b) => [-abs($a['z']), $a['label']] <=> [-abs($b['z']), $b['label']]);

        return array_slice($found, 0, self::MAX_ANOMALIES);
    }
}
