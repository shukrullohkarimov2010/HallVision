<?php

namespace App\Services\Forecast;

use App\Support\Stats;
use Carbon\CarbonImmutable;

/**
 * PHP twin of the ai-service heuristics (docs/06 section 6; ai-service/app/forecast.py): used when the service is
 * unreachable. Both must give the same numbers, so every rule and constant mirrors the Python implementation.
 *
 * Table array: table_id, status, seated_at?, guests, cleaning_started_at?, hour_of_day?, dow? (venue-local hour/ISO weekday).
 * History array: service_seconds, guests_peak, seated_hour, dow, cleaning_seconds?.
 *
 * @phpstan-type ForecastTableIn array{table_id: int, status: string, seated_at?: CarbonImmutable|null, guests?: int, cleaning_started_at?: CarbonImmutable|null, hour_of_day?: int|null, dow?: int|null}
 * @phpstan-type HistoryIn array{service_seconds: int, guests_peak: int, seated_hour: int, dow: int, cleaning_seconds?: int|null}
 * @phpstan-type TableOut array{table_id: int, status: string, remaining_seconds: int|null, predicted_free_at: string|null, method: string, soon_free: bool, cohort_size: int}
 */
final class PhpForecaster
{
    public const OCCUPIED = ['seated', 'waiting', 'serving'];

    public const DEFAULT_SERVICE_SECONDS = 75 * 60;

    public const MIN_COHORT = 8;

    public const HOUR_WINDOW = 2;

    public const MIN_REMAINING_OVERDUE = 300;

    public const DEFAULT_OVERDUE_REMAINING = 600;

    public const MIN_LONGER_SESSIONS = 5;

    public const SOON_FREE_SECONDS = 600;

    public const DEFAULT_CLEANING_SECONDS = 300;

    public const MIN_CLEANING_SAMPLES = 3;

    public const MIN_CLEANING_REMAINING = 60;

    public const FLOW_HORIZON_HOURS = 6;

    public const FLOW_WINDOW_DAYS = 56;

    public const FLOW_MIN_HISTORY_DAYS = 14;

    /**
     * @param  list<ForecastTableIn>  $tables
     * @param  list<HistoryIn>  $history
     * @return array{tables: list<TableOut>, next_free: array{table_id: int, predicted_free_at: string}|null}
     */
    public function tableRelease(CarbonImmutable $now, array $tables, array $history): array
    {
        $results = [];
        $best = null;
        foreach ($tables as $t) {
            $status = $t['status'];
            $method = 'default';
            $size = 0;
            if ($status === 'free') {
                $remaining = 0;
            } elseif (in_array($status, self::OCCUPIED, true)) {
                [$remaining, $method, $size] = $this->occupied($t, $now, $history);
            } elseif ($status === 'cleaning') {
                [$remaining, $method, $size] = $this->cleaning($t, $now, $history);
            } else {
                $remaining = null; // unknown / reserved: no basis for a forecast
            }
            $predicted = $remaining === null ? null : $now->addSeconds($remaining);
            $results[] = [
                'table_id' => $t['table_id'],
                'status' => $status,
                'remaining_seconds' => $remaining,
                'predicted_free_at' => $predicted?->utc()->format('Y-m-d\TH:i:s\Z'),
                'method' => $method,
                'soon_free' => $remaining !== null && $status !== 'free' && $remaining <= self::SOON_FREE_SECONDS,
                'cohort_size' => $size,
            ];
            if (in_array($status, self::OCCUPIED, true) && $predicted !== null && ($best === null || $predicted->lt($best[0]))) {
                $best = [$predicted, $t['table_id']];
            }
        }

        return [
            'tables' => $results,
            'next_free' => $best === null ? null : ['table_id' => $best[1], 'predicted_free_at' => $best[0]->utc()->format('Y-m-d\TH:i:s\Z')],
        ];
    }

    /**
     * @param  ForecastTableIn  $t
     * @param  list<HistoryIn>  $history
     * @return array{0: int, 1: string, 2: int} remaining seconds, method, cohort size
     */
    private function occupied(array $t, CarbonImmutable $now, array $history): array
    {
        $seatedAt = $t['seated_at'] ?? $now;
        $cohort = $this->cohort($history, (int) ($t['guests'] ?? 0), (int) ($t['dow'] ?? 1), (int) ($t['hour_of_day'] ?? 0));
        $elapsed = max(0.0, (float) ($now->getTimestamp() - $seatedAt->getTimestamp()));

        if ($cohort === null) {
            $typical = (float) self::DEFAULT_SERVICE_SECONDS;
            $durations = [];
            $method = 'default';
            $size = 0;
        } else {
            $durations = array_map(fn (array $s) => (float) $s['service_seconds'], $cohort);
            $typical = (float) Stats::median($durations);
            $method = 'cohort_median';
            $size = count($cohort);
        }

        if ($elapsed < $typical) {
            $remaining = $typical - $elapsed;
        } else {
            $longer = array_values(array_filter($durations, fn (float $d) => $d > $elapsed));
            $p25 = count($longer) < self::MIN_LONGER_SESSIONS
                ? (float) self::DEFAULT_OVERDUE_REMAINING
                : (float) Stats::percentile(array_map(fn (float $d) => $d - $elapsed, $longer), 0.25);
            $remaining = max((float) self::MIN_REMAINING_OVERDUE, $p25);
        }

        return [$this->round($remaining), $method, $size];
    }

    /**
     * @param  ForecastTableIn  $t
     * @param  list<HistoryIn>  $history
     * @return array{0: int, 1: string, 2: int}
     */
    private function cleaning(array $t, CarbonImmutable $now, array $history): array
    {
        $samples = [];
        foreach ($history as $s) {
            if (($s['cleaning_seconds'] ?? null) !== null) {
                $samples[] = (float) $s['cleaning_seconds'];
            }
        }
        if (count($samples) >= self::MIN_CLEANING_SAMPLES) {
            $median = (float) Stats::median($samples);
            $method = 'cohort_median';
        } else {
            $median = (float) self::DEFAULT_CLEANING_SECONDS;
            $method = 'default';
        }
        $startedAt = $t['cleaning_started_at'] ?? $now;
        $elapsed = max(0.0, (float) ($now->getTimestamp() - $startedAt->getTimestamp()));

        return [$this->round(max((float) self::MIN_CLEANING_REMAINING, $median - $elapsed)), $method, count($samples)];
    }

    /**
     * Same guests bucket, same day type, seated hour within +-2 h (circular); widened (no hour, then no day type)
     * until it has MIN_COHORT sessions; null if even the widest is too small.
     *
     * @param  list<HistoryIn>  $history
     * @return list<HistoryIn>|null
     */
    private function cohort(array $history, int $guests, int $dow, int $hour): ?array
    {
        $bucket = $this->guestsBucket($guests);
        $sameBucket = array_values(array_filter($history, fn (array $s) => $this->guestsBucket($s['guests_peak']) === $bucket));
        $sameDay = array_values(array_filter($sameBucket, fn (array $s) => $this->weekend($s['dow']) === $this->weekend($dow)));
        $narrow = array_values(array_filter($sameDay, fn (array $s) => $this->hourDistance($s['seated_hour'], $hour) <= self::HOUR_WINDOW));

        foreach ([$narrow, $sameDay, $sameBucket] as $candidate) {
            if (count($candidate) >= self::MIN_COHORT) {
                return $candidate;
            }
        }

        return null;
    }

    private function guestsBucket(int $guests): int
    {
        return $guests <= 2 ? 0 : ($guests <= 4 ? 1 : 2);
    }

    private function weekend(int $dow): bool
    {
        return $dow >= 6;
    }

    private function hourDistance(int $a, int $b): int
    {
        $d = abs($a - $b);

        return min($d, 24 - $d);
    }

    private function round(float $x): int
    {
        return (int) floor($x + 0.5);
    }

    // ----------------------------------------------------------------------------------------- flow

    /**
     * Expected guests and load for the next 6 hours: mean of the same (local weekday, hour) over 8 weeks times a trend.
     *
     * @param  list<array{bucket_start: CarbonImmutable, guests_in: int|null, occupancy: float|null}>  $history  hourly buckets
     * @return array{flow_next_hours: list<array{hour: string, expected_occupancy: float|null, expected_guests_in: float|null}>|null, trend_k: float|null, reason: string|null}
     */
    public function flow(CarbonImmutable $now, string $timezone, array $history): array
    {
        $now = $now->utc();
        $done = array_values(array_filter($history, fn (array $b) => $b['bucket_start']->getTimestamp() + 3600 <= $now->getTimestamp()));
        if ($done === [] || $now->getTimestamp() - min(array_map(fn (array $b) => $b['bucket_start']->getTimestamp(), $done)) < self::FLOW_MIN_HISTORY_DAYS * 86400) {
            return ['flow_next_hours' => null, 'trend_k' => null, 'reason' => 'insufficient_history'];
        }
        $windowStart = $now->getTimestamp() - self::FLOW_WINDOW_DAYS * 86400;
        $recent = array_values(array_filter($done, fn (array $b) => $b['bucket_start']->getTimestamp() >= $windowStart));

        $guests = [];
        $occupancy = [];
        foreach ($recent as $b) {
            $local = $b['bucket_start']->setTimezone($timezone);
            $key = $local->dayOfWeekIso * 100 + (int) $local->format('G');
            if ($b['guests_in'] !== null) {
                $guests[$key][] = (float) $b['guests_in'];
            }
            if ($b['occupancy'] !== null) {
                $occupancy[$key][] = (float) $b['occupancy'];
            }
        }

        $lastFullHour = $now->startOfHour();
        $k = $this->trend($recent, $lastFullHour);
        $hours = [];
        for ($i = 0; $i < self::FLOW_HORIZON_HOURS; $i++) {
            $start = $lastFullHour->addHours($i + 1);
            $local = $start->setTimezone($timezone);
            $key = $local->dayOfWeekIso * 100 + (int) $local->format('G');
            $g = Stats::mean($guests[$key] ?? []);
            $o = Stats::mean($occupancy[$key] ?? []);
            $hours[] = [
                'hour' => $start->format('Y-m-d\TH:i:s\Z'),
                'expected_occupancy' => $o === null ? null : round(min(1.0, $o * $k), 4),
                'expected_guests_in' => $g === null ? null : round($g * $k, 1),
            ];
        }

        return ['flow_next_hours' => $hours, 'trend_k' => round($k, 4), 'reason' => null];
    }

    /**
     * k = clamp(sum of the last 7 days / mean of the same 7-day windows 1..4 weeks earlier, 0.7, 1.3); 1.0 without a baseline.
     *
     * @param  list<array{bucket_start: CarbonImmutable, guests_in: int|null, occupancy: float|null}>  $buckets
     */
    private function trend(array $buckets, CarbonImmutable $now): float
    {
        if ($buckets === []) {
            return 1.0;
        }
        $week = 7 * 86400;
        $earliest = min(array_map(fn (array $b) => $b['bucket_start']->getTimestamp(), $buckets));
        $nowTs = $now->getTimestamp();

        foreach (['guests_in', 'occupancy'] as $attr) {
            $last = $this->windowSum($buckets, $nowTs - $week, $nowTs, $attr);
            $prev = [];
            for ($i = 1; $i <= 4; $i++) {
                if ($nowTs - $week * ($i + 1) >= $earliest) {
                    $s = $this->windowSum($buckets, $nowTs - $week * ($i + 1), $nowTs - $week * $i, $attr);
                    if ($s !== null) {
                        $prev[] = $s;
                    }
                }
            }
            if ($last === null && $prev === []) {
                continue;
            }
            if ($prev === []) {
                return 1.0;
            }
            $prevAvg = array_sum($prev) / count($prev);
            if ($prevAvg <= 0) {
                return 1.0;
            }

            return min(1.3, max(0.7, ($last ?? 0.0) / $prevAvg));
        }

        return 1.0;
    }

    /** @param  list<array{bucket_start: CarbonImmutable, guests_in: int|null, occupancy: float|null}>  $buckets */
    private function windowSum(array $buckets, int $start, int $end, string $attr): ?float
    {
        $values = [];
        foreach ($buckets as $b) {
            $ts = $b['bucket_start']->getTimestamp();
            if ($ts >= $start && $ts < $end && $b[$attr] !== null) {
                $values[] = (float) $b[$attr];
            }
        }

        return $values === [] ? null : array_sum($values);
    }
}
