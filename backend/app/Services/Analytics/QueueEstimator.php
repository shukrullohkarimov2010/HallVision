<?php

namespace App\Services\Analytics;

use App\Enums\EventType;
use App\Models\CameraArea;
use App\Models\FlowCount;
use App\Models\TableEvent;
use App\Models\Venue;
use App\Support\Stats;
use Carbon\CarbonImmutable;

/**
 * Entrance queue for the hall map (docs/03 section 6, docs/06 section 5):
 * est_wait_min = ceil(length / max(1, free + soon_free) * median_gap_min).
 */
final class QueueEstimator
{
    /** Default gap between two released tables, minutes. */
    public const DEFAULT_GAP_MINUTES = 5.0;

    /** A queue measurement older than this is considered stale (the edge may be offline). */
    public const FRESH_SECONDS = 300;

    /** Window of table releases used for the median gap. */
    public const GAP_WINDOW_HOURS = 3;

    /**
     * @return array{length: int, est_wait_min: int}|null null when no queue area is configured or no fresh data
     */
    public function estimate(Venue $venue, int $freeCount, int $soonFreeCount, ?CarbonImmutable $now = null): ?array
    {
        $now ??= CarbonImmutable::now();
        $length = $this->length($venue, $now);
        if ($length === null) {
            return null;
        }

        $estimate = $length === 0
            ? 0
            : (int) ceil($length / max(1, $freeCount + $soonFreeCount) * $this->medianGapMinutes($venue, $now));

        return ['length' => $length, 'est_wait_min' => $estimate];
    }

    /** Current queue length: the latest fresh bucket of every queue area, rounded up, summed. */
    public function length(Venue $venue, CarbonImmutable $now): ?int
    {
        $areaIds = CameraArea::query()
            ->where('type', 'queue_area')
            ->whereHas('camera', fn ($q) => $q->where('venue_id', $venue->id))
            ->pluck('id')->all();
        if ($areaIds === []) {
            return null;
        }

        $rows = FlowCount::query()
            ->where('venue_id', $venue->id)
            ->whereIn('area_id', $areaIds)
            ->whereNotNull('queue_avg')
            ->where('bucket_start', '>=', $now->subSeconds(self::FRESH_SECONDS)->startOfMinute())
            ->orderBy('bucket_start')
            ->get(['area_id', 'queue_avg', 'bucket_start']);
        if ($rows->isEmpty()) {
            return null;
        }

        return (int) $rows->groupBy('area_id')->sum(fn ($g) => (int) ceil((float) $g->last()->queue_avg - 1e-9));
    }

    /** Median interval between table releases (`table.cleaned`) of the last 3 hours, 5 minutes if unknown. */
    public function medianGapMinutes(Venue $venue, CarbonImmutable $now): float
    {
        return $this->medianGapMinutesBetween($venue, $now->subHours(self::GAP_WINDOW_HOURS), $now);
    }

    /** Median interval between table releases (`table.cleaned`) inside [from, to], 5 minutes if unknown. */
    public function medianGapMinutesBetween(Venue $venue, CarbonImmutable $from, CarbonImmutable $to): float
    {
        $times = TableEvent::query()
            ->where('venue_id', $venue->id)
            ->where('type', EventType::TableCleaned->value)
            ->where('occurred_at', '>=', $from)
            ->where('occurred_at', '<=', $to)
            ->orderBy('occurred_at')
            ->pluck('occurred_at')
            ->map(fn ($t) => CarbonImmutable::parse($t)->getTimestamp())
            ->all();

        $gaps = [];
        for ($i = 1; $i < count($times); $i++) {
            $gaps[] = ($times[$i] - $times[$i - 1]) / 60;
        }

        return Stats::median($gaps) ?: self::DEFAULT_GAP_MINUTES;
    }
}
