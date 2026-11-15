<?php

namespace App\Services\Analytics;

use App\Models\MetricsDaily;
use App\Models\MetricsHourly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Reads the pre-aggregated metrics (metrics_hourly / metrics_daily) as series of any granularity.
 * `bucket` is the UTC instant at which the bucket starts: the hour, the local midnight of the day, or the local
 * midnight of the Monday of the week.
 *
 * @phpstan-type Point array{bucket: CarbonImmutable, occupancy_avg: float, occupied_tables_avg: float, sessions_started: int, sessions_closed: int, guests_in: int, guests_present_max: int, wait_avg_sec: int|null, wait_p90_sec: int|null, wait_exceeded_count: int, turnover_avg_sec: int|null, cleaning_avg_sec: int|null, queue_max: int|null, false_alarm_count: int}
 */
final class MetricsReader
{
    /** @return list<Point> */
    public function series(AnalyticsQuery $q): array
    {
        return match ($q->granularity) {
            'hour' => $this->hourly($q),
            'day' => $this->daily($q),
            default => $this->weekly($q),
        };
    }

    /** @return list<Point> */
    public function hourly(AnalyticsQuery $q): array
    {
        return MetricsHourly::query()
            ->where('venue_id', $q->venue->id)->where('zone_id', $q->zoneId)
            ->where('bucket_start', '>=', $q->fromUtc)->where('bucket_start', '<', $q->toUtc)
            ->orderBy('bucket_start')->get()
            ->map(fn (MetricsHourly $r) => $this->point($r->bucket_start->toImmutable()->utc(), $r))
            ->values()->all();
    }

    /** @return list<Point> */
    public function daily(AnalyticsQuery $q): array
    {
        return MetricsDaily::query()
            ->where('venue_id', $q->venue->id)->where('zone_id', $q->zoneId)
            ->where('bucket_date', '>=', $q->fromDateString())->where('bucket_date', '<=', $q->toDateString())
            ->orderBy('bucket_date')->get()
            ->map(fn (MetricsDaily $r) => $this->point(CarbonImmutable::parse($r->bucket_date->toDateString(), $q->timezone)->startOfDay()->utc(), $r))
            ->values()->all();
    }

    /**
     * Weeks (Monday-based, local) built from the daily rows inside the range. Counts are summed, occupancy is the mean
     * of the days, peaks are maxima, waits are averaged with the sessions as weights (the weekly p90 is that weighted
     * mean of daily p90 values - an approximation, the exact one needs the sessions, see /analytics/waiting).
     *
     * @return list<Point>
     */
    public function weekly(AnalyticsQuery $q): array
    {
        $weeks = [];
        foreach ($this->daily($q) as $p) {
            $weekStart = $p['bucket']->setTimezone($q->timezone)->startOfWeek()->startOfDay()->utc();
            $weeks[$weekStart->getTimestamp()][] = $p;
        }
        ksort($weeks);

        $out = [];
        foreach ($weeks as $ts => $days) {
            $weighted = function (string $key, string $weightKey) use ($days): ?int {
                $sum = 0;
                $weight = 0;
                foreach ($days as $d) {
                    if ($d[$key] !== null) {
                        $w = max(1, $d[$weightKey]);
                        $sum += $d[$key] * $w;
                        $weight += $w;
                    }
                }

                return $weight > 0 ? (int) round($sum / $weight) : null;
            };
            $mean = fn (string $key, int $digits): float => round(array_sum(array_column($days, $key)) / count($days), $digits);
            $queue = array_filter(array_column($days, 'queue_max'), fn ($v) => $v !== null);

            $out[] = [
                'bucket' => CarbonImmutable::createFromTimestampUTC($ts),
                'occupancy_avg' => $mean('occupancy_avg', 4),
                'occupied_tables_avg' => $mean('occupied_tables_avg', 2),
                'sessions_started' => array_sum(array_column($days, 'sessions_started')),
                'sessions_closed' => array_sum(array_column($days, 'sessions_closed')),
                'guests_in' => array_sum(array_column($days, 'guests_in')),
                'guests_present_max' => max(array_column($days, 'guests_present_max')),
                'wait_avg_sec' => $weighted('wait_avg_sec', 'sessions_started'),
                'wait_p90_sec' => $weighted('wait_p90_sec', 'sessions_started'),
                'wait_exceeded_count' => array_sum(array_column($days, 'wait_exceeded_count')),
                'turnover_avg_sec' => $weighted('turnover_avg_sec', 'sessions_closed'),
                'cleaning_avg_sec' => $weighted('cleaning_avg_sec', 'sessions_closed'),
                'queue_max' => $queue === [] ? null : max($queue),
                'false_alarm_count' => array_sum(array_column($days, 'false_alarm_count')),
            ];
        }

        return $out;
    }

    /** @return Point */
    private function point(CarbonImmutable $bucket, Model $r): array
    {
        $a = $r->getAttributes();
        $int = fn (string $key): ?int => ($a[$key] ?? null) === null ? null : (int) $a[$key];

        return [
            'bucket' => $bucket,
            'occupancy_avg' => (float) $a['occupancy_avg'],
            'occupied_tables_avg' => (float) $a['occupied_tables_avg'],
            'sessions_started' => (int) $a['sessions_started'],
            'sessions_closed' => (int) $a['sessions_closed'],
            'guests_in' => (int) $a['guests_in'],
            'guests_present_max' => (int) $a['guests_present_max'],
            'wait_avg_sec' => $int('wait_avg_sec'),
            'wait_p90_sec' => $int('wait_p90_sec'),
            'wait_exceeded_count' => (int) $a['wait_exceeded_count'],
            'turnover_avg_sec' => $int('turnover_avg_sec'),
            'cleaning_avg_sec' => $int('cleaning_avg_sec'),
            'queue_max' => $int('queue_max'),
            'false_alarm_count' => (int) $a['false_alarm_count'],
        ];
    }

    /**
     * Mean `occupancy_avg` of the hourly rows per (ISO weekday, local hour); `occupancy` is null for fewer than 2 rows.
     *
     * @return list<array{dow: int, hour: int, occupancy: float|null}>
     */
    public function hourlyProfile(AnalyticsQuery $q): array
    {
        $cells = [];
        foreach ($this->hourly($q) as $p) {
            $local = $p['bucket']->setTimezone($q->timezone);
            $cells[$local->dayOfWeekIso * 100 + (int) $local->format('G')][] = $p['occupancy_avg'];
        }
        ksort($cells);

        $matrix = [];
        foreach ($cells as $key => $values) {
            $matrix[] = [
                'dow' => intdiv($key, 100),
                'hour' => $key % 100,
                'occupancy' => count($values) >= 2 ? round(array_sum($values) / count($values), 4) : null,
            ];
        }

        return $matrix;
    }
}
