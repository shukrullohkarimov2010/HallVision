<?php

namespace App\Services\Analytics;

use App\Exceptions\ApiException;
use App\Models\Venue;
use App\Models\Zone;
use App\Services\Billing\PlanLimits;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Parsed and authorized query of an analytics endpoint (docs/03 section 8): `venue_id`, `from`, `to` (local dates of the
 * venue), `granularity`, `zone_id`. Order of checks: venue_id given (422) -> venue in the organization (404) -> role
 * (403) -> rest of the parameters (422) -> history depth of the plan (402).
 */
final class AnalyticsQuery
{
    public const MAX_DAYS = 366;

    public const GRANULARITIES = ['hour', 'day', 'week'];

    private function __construct(
        public readonly Venue $venue,
        public readonly string $timezone,
        /** First local date of the range, local midnight. */
        public readonly CarbonImmutable $fromDate,
        /** Last local date of the range (inclusive), local midnight. */
        public readonly CarbonImmutable $toDate,
        public readonly CarbonImmutable $fromUtc,
        /** Exclusive end of the range: local midnight after `to_date`. */
        public readonly CarbonImmutable $toUtc,
        public readonly string $granularity,
        public readonly int $zoneId,
    ) {}

    /**
     * @param  string  $ability  Gate ability checked against the venue
     * @param  int  $defaultDays  length of the default range ending today
     */
    public static function fromRequest(Request $request, string $ability, int $defaultDays = 7): self
    {
        $request->validate(['venue_id' => ['required', 'integer', 'min:1']]);
        $venue = Venue::query()->find((int) $request->input('venue_id')) ?? throw ApiException::notFound();
        Gate::authorize($ability, $venue);

        $data = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'granularity' => ['sometimes', 'in:'.implode(',', self::GRANULARITIES)],
            'zone_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $tz = $venue->timezone ?: 'UTC';
        $today = CarbonImmutable::now($tz)->startOfDay();
        $to = isset($data['to']) ? CarbonImmutable::parse($data['to'], $tz)->startOfDay() : $today;
        $from = isset($data['from']) ? CarbonImmutable::parse($data['from'], $tz)->startOfDay() : $to->subDays($defaultDays - 1);

        if ($from->gt($to)) {
            throw ValidationException::withMessages(['to' => [__('errors.analytics_range_order')]]);
        }
        $days = (int) $from->diffInDays($to) + 1;
        if ($days > self::MAX_DAYS) {
            throw ValidationException::withMessages(['to' => [__('errors.analytics_range_too_long')]]);
        }

        $zoneId = 0;
        if (isset($data['zone_id'])) {
            $zoneId = (Zone::query()->where('venue_id', $venue->id)->find((int) $data['zone_id']) ?? throw ApiException::notFound())->id;
        }

        $historyDays = PlanLimits::historyDays($venue->organization ?? throw ApiException::notFound());
        $oldest = $today->subDays($historyDays);
        if ($from->lt($oldest)) {
            throw ApiException::planLimitReached(['limit' => $historyDays, 'current' => (int) $from->diffInDays($today), 'feature' => 'history_days']);
        }

        $granularity = $data['granularity'] ?? ($days <= 3 ? 'hour' : 'day');

        return new self($venue, $tz, $from, $to, $from->utc(), $to->addDay()->startOfDay()->utc(), $granularity, $zoneId);
    }

    /** Local-date bounds as Y-m-d strings (metrics_daily.bucket_date). */
    public function fromDateString(): string
    {
        return $this->fromDate->toDateString();
    }

    public function toDateString(): string
    {
        return $this->toDate->toDateString();
    }
}
