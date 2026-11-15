<?php

namespace App\Services\Reports;

use App\Models\AiReport;
use App\Models\Venue;
use App\Services\Billing\PlanLimits;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * `reports:generate` (docs/01 section 7): the scheduler runs every hour, a venue is processed in the hour in which its
 * local clock shows 08:xx, so each time zone gets its reports once a day. A report that already exists is kept (a re-run
 * of the hour never calls the LLM twice), a period without any data is skipped, one failing venue never stops the rest.
 */
final class ScheduledReports
{
    public const HOUR = 8;

    public function __construct(private readonly AiReportGenerator $generator, private readonly ReportDataBuilder $data) {}

    /** @return int number of reports written */
    public function run(CarbonImmutable $now, ?int $onlyVenueId = null): int
    {
        $venues = Tenant::withoutScope(fn () => Venue::query()->with('organization')->when($onlyVenueId, fn ($q, $id) => $q->whereKey($id))->get());
        $written = 0;
        foreach ($venues as $venue) {
            $local = $now->setTimezone($venue->timezone ?: 'UTC');
            $organization = $venue->organization;
            if ($organization === null || ($onlyVenueId === null && (int) $local->format('G') !== self::HOUR)) {
                continue;
            }
            if (! PlanLimits::hasFeature($organization, 'ai_reports') || ! PlanLimits::isOperational($organization)) {
                continue;
            }

            $yesterday = $local->startOfDay()->subDay();
            $periods = [['daily', $yesterday, $yesterday]];
            if ($local->dayOfWeekIso === 1) {
                $periods[] = ['weekly', $yesterday->subDays(6), $yesterday];
            }
            foreach ($periods as [$type, $start, $end]) {
                try {
                    $written += $this->one($venue, $type, $start, $end);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        return $written;
    }

    private function one(Venue $venue, string $type, CarbonImmutable $start, CarbonImmutable $end): int
    {
        $language = in_array($venue->locale, ['ru', 'tg', 'en'], true) ? $venue->locale : 'ru';
        $exists = Tenant::runAs($venue->organization_id, fn () => AiReport::query()
            ->where('venue_id', $venue->id)->where('period_type', $type)->where('period_start', $start->toDateString())->where('language', $language)->exists());
        if ($exists || ! $this->data->hasData($venue, $start, $end)) {
            return 0;
        }
        $this->generator->generate($venue, $type, $start, $end, manual: false);

        return 1;
    }
}
