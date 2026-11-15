<?php

use App\Services\Forecast\PhpForecaster;
use Carbon\CarbonImmutable;

/** Closed sessions of the history: [service_seconds, guests_peak, seated_hour, dow, cleaning_seconds]. */
function fcHistory(int $count, int $service = 3600, int $guests = 2, int $hour = 13, int $dow = 1, ?int $cleaning = 300): array
{
    return array_fill(0, $count, ['service_seconds' => $service, 'guests_peak' => $guests, 'seated_hour' => $hour, 'dow' => $dow, 'cleaning_seconds' => $cleaning]);
}

/** One occupied table seated `$minutesAgo` minutes before `$now` (Monday 13:xx). */
function fcTable(CarbonImmutable $now, int $minutesAgo, int $guests = 2, string $status = 'serving', int $hour = 13, int $dow = 1, int $id = 1): array
{
    return ['table_id' => $id, 'status' => $status, 'seated_at' => $now->subMinutes($minutesAgo), 'guests' => $guests, 'hour_of_day' => $hour, 'dow' => $dow];
}

function fcOne(array $table, array $history, ?CarbonImmutable $now = null): array
{
    return (new PhpForecaster)->tableRelease($now ?? CarbonImmutable::parse('2026-11-16T09:00:00Z'), [$table], $history)['tables'][0];
}

describe('table release forecast (docs/06 section 6, docs/08 section 5)', function () {
    beforeEach(fn () => $this->now = CarbonImmutable::parse('2026-11-16T09:00:00Z'));

    it('uses the median of a cohort of 10 sessions of 60 minutes', function () {
        $r = fcOne(fcTable($this->now, 45), fcHistory(10));
        expect($r)->toMatchArray(['remaining_seconds' => 900, 'method' => 'cohort_median', 'soon_free' => false, 'cohort_size' => 10, 'predicted_free_at' => '2026-11-16T09:15:00Z']);

        $r = fcOne(fcTable($this->now, 55), fcHistory(10));
        expect($r)->toMatchArray(['remaining_seconds' => 300, 'method' => 'cohort_median', 'soon_free' => true]);
    });

    it('falls back to the default 75 minutes without history', function () {
        $r = fcOne(fcTable($this->now, 0), []);
        expect($r)->toMatchArray(['remaining_seconds' => 4500, 'method' => 'default', 'soon_free' => false, 'cohort_size' => 0]);

        expect(fcOne(fcTable($this->now, 30), fcHistory(7))['remaining_seconds'])->toBe(2700)   // 7 sessions are not a cohort
            ->and(fcOne(fcTable($this->now, 30), fcHistory(7))['method'])->toBe('default');
    });

    it('widens the cohort: first no hour filter, then no day-type filter', function () {
        // 8 sessions at 20:00 on weekdays: too far for +-2 h, taken once the hour filter is dropped
        $r = fcOne(fcTable($this->now, 30), fcHistory(8, service: 5400, hour: 20));
        expect($r)->toMatchArray(['method' => 'cohort_median', 'cohort_size' => 8, 'remaining_seconds' => 3600]);

        // 8 weekend sessions for a weekday table: taken once the day-type filter is dropped too
        $r = fcOne(fcTable($this->now, 30), fcHistory(8, service: 5400, hour: 20, dow: 6));
        expect($r)->toMatchArray(['method' => 'cohort_median', 'cohort_size' => 8, 'remaining_seconds' => 3600]);

        // the guests bucket is never dropped: 8 sessions of big parties do not help a table of 2
        expect(fcOne(fcTable($this->now, 30), fcHistory(8, guests: 6))['method'])->toBe('default');
    });

    it('treats the hour distance as circular over midnight', function () {
        // table seated at 23:xx, sessions at 01:xx are 2 hours away
        $r = fcOne(fcTable($this->now, 30, hour: 23), fcHistory(8, hour: 1, service: 3000));
        expect($r)->toMatchArray(['cohort_size' => 8, 'remaining_seconds' => 1200]);
    });

    it('estimates an overdue table from the sessions that lasted longer', function () {
        $durations = [3000, 3300, 3600, 3600, 3600, 3900, 4200, 4500, 4800, 5100];   // median 3750
        $history = array_map(fn ($d) => fcHistory(1, service: $d)[0], $durations);

        // 3800 s elapsed (past the median): five sessions are longer (+100, +400, +700, +1000, +1300): p25 = 400 s
        $r = fcOne(['table_id' => 1, 'status' => 'serving', 'seated_at' => $this->now->subSeconds(3800), 'guests' => 2, 'hour_of_day' => 13, 'dow' => 1], $history);
        expect($r['remaining_seconds'])->toBe(400)->and($r['soon_free'])->toBeTrue();

        // 3950 s elapsed: only four sessions are longer -> the default 600 s
        $r = fcOne(['table_id' => 1, 'status' => 'serving', 'seated_at' => $this->now->subSeconds(3950), 'guests' => 2, 'hour_of_day' => 13, 'dow' => 1], $history);
        expect($r['remaining_seconds'])->toBe(600)->and($r['soon_free'])->toBeTrue();

        // far beyond everything: at least 300 s ... and the default 600 s is bigger
        $r = fcOne(fcTable($this->now, 200), $history);
        expect($r['remaining_seconds'])->toBe(600);
    });

    it('predicts cleaning from the median cleaning time, with a floor of 60 s', function () {
        $cleaning = fn (int $ago) => ['table_id' => 4, 'status' => 'cleaning', 'cleaning_started_at' => $this->now->subSeconds($ago)];

        expect(fcOne($cleaning(100), fcHistory(10, cleaning: 400)))->toMatchArray(['remaining_seconds' => 300, 'method' => 'cohort_median', 'cohort_size' => 10, 'soon_free' => true])
            ->and(fcOne($cleaning(100), fcHistory(2, cleaning: 400)))->toMatchArray(['remaining_seconds' => 200, 'method' => 'default'])   // fewer than 3 samples: 300 s
            ->and(fcOne($cleaning(1000), []))->toMatchArray(['remaining_seconds' => 60]);
    });

    it('gives free tables 0 and no soon_free, unknown and reserved nothing', function () {
        $r = (new PhpForecaster)->tableRelease($this->now, [
            ['table_id' => 1, 'status' => 'free'], ['table_id' => 2, 'status' => 'unknown'], ['table_id' => 3, 'status' => 'reserved'],
        ], fcHistory(10));

        expect($r['tables'][0])->toMatchArray(['remaining_seconds' => 0, 'soon_free' => false, 'predicted_free_at' => '2026-11-16T09:00:00Z'])
            ->and($r['tables'][1])->toMatchArray(['remaining_seconds' => null, 'soon_free' => false, 'predicted_free_at' => null])
            ->and($r['tables'][2])->toMatchArray(['remaining_seconds' => null, 'soon_free' => false])
            ->and($r['next_free'])->toBeNull();
    });

    it('picks next_free among the occupied tables only', function () {
        $r = (new PhpForecaster)->tableRelease($this->now, [
            fcTable($this->now, 10, id: 1), fcTable($this->now, 50, id: 2), fcTable($this->now, 30, id: 3),
            ['table_id' => 4, 'status' => 'cleaning', 'cleaning_started_at' => $this->now->subSeconds(100)],
        ], fcHistory(10));

        expect($r['next_free'])->toBe(['table_id' => 2, 'predicted_free_at' => '2026-11-16T09:10:00Z']);
    });
});

describe('flow forecast', function () {
    /** Hourly buckets for `$days` days ending at the last full hour before `$now`. */
    function fcBuckets(CarbonImmutable $now, int $days, Closure $guests, Closure $occupancy): array
    {
        $end = $now->startOfHour();
        $out = [];
        for ($t = $end->subDays($days); $t->lt($end); $t = $t->addHour()) {
            $out[] = ['bucket_start' => $t, 'guests_in' => $guests($t), 'occupancy' => $occupancy($t)];
        }

        return $out;
    }

    beforeEach(fn () => $this->now = CarbonImmutable::parse('2026-11-16T09:30:00Z'));

    it('averages the same weekday and hour and applies no trend on a flat history', function () {
        $r = (new PhpForecaster)->flow($this->now, 'Asia/Almaty', fcBuckets($this->now, 21, fn () => 10, fn () => 0.5));

        expect($r['reason'])->toBeNull()->and($r['trend_k'])->toBe(1.0)->and($r['flow_next_hours'])->toHaveCount(6)
            ->and($r['flow_next_hours'][0])->toBe(['hour' => '2026-11-16T10:00:00Z', 'expected_occupancy' => 0.5, 'expected_guests_in' => 10.0])
            ->and($r['flow_next_hours'][5]['hour'])->toBe('2026-11-16T15:00:00Z');
    });

    it('applies the trend coefficient, clamped to 0.7..1.3', function () {
        $lastWeek = $this->now->startOfHour()->subDays(7);
        $r = (new PhpForecaster)->flow($this->now, 'Asia/Almaty', fcBuckets($this->now, 21, fn ($t) => $t->gte($lastWeek) ? 20 : 10, fn () => 0.9));

        // last 7 days = 2 x the weeks before: k = 2 -> 1.3; same (dow, hour): two old values 10 and one new 20 -> mean 13.33
        expect($r['trend_k'])->toBe(1.3)->and($r['flow_next_hours'][0]['expected_guests_in'])->toBe(17.3)
            ->and($r['flow_next_hours'][0]['expected_occupancy'])->toBe(1.0);   // 0.9 * 1.3 is capped at 1

        $r = (new PhpForecaster)->flow($this->now, 'Asia/Almaty', fcBuckets($this->now, 21, fn ($t) => $t->gte($lastWeek) ? 1 : 10, fn () => 0.5));
        expect($r['trend_k'])->toBe(0.7);
    });

    it('returns null for less than two weeks of history', function () {
        $r = (new PhpForecaster)->flow($this->now, 'Asia/Almaty', fcBuckets($this->now, 13, fn () => 10, fn () => 0.5));
        expect($r)->toBe(['flow_next_hours' => null, 'trend_k' => null, 'reason' => 'insufficient_history'])
            ->and((new PhpForecaster)->flow($this->now, 'UTC', []))->toBe(['flow_next_hours' => null, 'trend_k' => null, 'reason' => 'insufficient_history']);
    });

    it('leaves the slots without samples null', function () {
        // only Mondays (venue local) have data
        $r = (new PhpForecaster)->flow($this->now, 'UTC', fcBuckets($this->now, 21, fn ($t) => $t->dayOfWeekIso === 1 ? 10 : null, fn ($t) => $t->dayOfWeekIso === 1 ? 0.4 : null));

        expect($r['flow_next_hours'][0]['expected_guests_in'])->toBe(10.0);   // Monday 10:00 UTC
        $r = (new PhpForecaster)->flow($this->now->addDay(), 'UTC', fcBuckets($this->now->addDay(), 21, fn ($t) => $t->dayOfWeekIso === 1 ? 10 : null, fn ($t) => $t->dayOfWeekIso === 1 ? 0.4 : null));
        expect($r['flow_next_hours'][0])->toBe(['hour' => '2026-11-17T10:00:00Z', 'expected_occupancy' => null, 'expected_guests_in' => null]);
    });
});
