<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Process-independent counters for the Prometheus endpoint (docs/01 section 9). Values live in the cache store (the
 * `cache` table, Redis is not used), so every queue worker adds to the same series; counters are monotonic and
 * survive restarts of the workers, not a cache flush.
 */
final class Metrics
{
    /** Upper bounds (seconds) of the observation-latency histogram; the 3 s bucket is the docs/08 section 8 target. */
    public const LATENCY_BUCKETS = [0.25, 0.5, 1.0, 2.0, 3.0, 5.0, 10.0, 30.0, 60.0];

    private const PREFIX = 'metrics:';

    /**
     * Records how long observations took from `occurred_at` on the edge to a committed table state.
     *
     * Each observation increments only the counter of its own bucket (the scrape makes the buckets cumulative): a job
     * of 20 observations then costs 3-4 counter updates instead of one per bucket, which matters because the database
     * cache store turns every update into a locking transaction.
     *
     * @param  list<float>  $latencies  seconds
     */
    public static function observeObservationLatency(array $latencies): void
    {
        if ($latencies === []) {
            return;
        }

        $buckets = [];
        $sumMs = 0;
        foreach ($latencies as $seconds) {
            $seconds = max(0.0, $seconds);
            $sumMs += (int) round($seconds * 1000);
            $slot = count(self::LATENCY_BUCKETS); // beyond the last bound: only in +Inf (the count)
            foreach (self::LATENCY_BUCKETS as $i => $le) {
                if ($seconds <= $le) {
                    $slot = $i;
                    break;
                }
            }
            $buckets[$slot] = ($buckets[$slot] ?? 0) + 1;
        }

        foreach ($buckets as $slot => $n) {
            self::increment('obs_latency_slot:'.$slot, $n);
        }
        self::increment('obs_latency_sum_ms', $sumMs);
        self::increment('obs_latency_count', count($latencies));
    }

    /** @return array{buckets: list<int>, sum: float, count: int} cumulative bucket counts, like the Prometheus `le` series */
    public static function observationLatency(): array
    {
        $slots = count(self::LATENCY_BUCKETS);
        $keys = [];
        foreach (range(0, $slots - 1) as $i) {
            $keys[] = self::PREFIX.'obs_latency_slot:'.$i;
        }
        $keys[] = self::PREFIX.'obs_latency_sum_ms';
        $keys[] = self::PREFIX.'obs_latency_count';
        $values = Cache::many($keys);

        $buckets = [];
        $running = 0;
        for ($i = 0; $i < $slots; $i++) {
            $running += (int) ($values[self::PREFIX.'obs_latency_slot:'.$i] ?? 0);
            $buckets[] = $running;
        }

        return [
            'buckets' => $buckets,
            'sum' => (int) ($values[self::PREFIX.'obs_latency_sum_ms'] ?? 0) / 1000,
            'count' => (int) ($values[self::PREFIX.'obs_latency_count'] ?? 0),
        ];
    }

    private static function increment(string $key, int $by): void
    {
        $store = Cache::store();
        // the store returns false while the counter does not exist yet
        if ($store->increment(self::PREFIX.$key, $by) === false) {
            $store->add(self::PREFIX.$key, 0);
            $store->increment(self::PREFIX.$key, $by);
        }
    }
}
