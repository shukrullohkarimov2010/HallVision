<?php

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * Opening hours and quiet hours in the venue time zone (docs/02 venues.working_hours, docs/06 sections 4.2 and 5).
 * working_hours: {"mon": [["10:00","23:00"]], ...} - intervals inside one day (validated in T09); an empty or
 * missing configuration means "always open". quiet_hours: {"from":"01:00","to":"09:00"}, may cross midnight.
 */
final class WorkingHours
{
    private const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    /** @param  array<string, mixed>|null  $hours */
    public static function isOpen(?array $hours, string $timezone, CarbonInterface $at): bool
    {
        if ($hours === null || $hours === []) {
            return true;
        }

        $local = $at->copy()->setTimezone($timezone);
        $day = self::DAYS[$local->dayOfWeekIso - 1];
        $now = $local->format('H:i');

        foreach ((array) ($hours[$day] ?? []) as $interval) {
            if (is_array($interval) && count($interval) === 2 && $now >= (string) $interval[0] && $now < (string) $interval[1]) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>|null  $quiet */
    public static function isQuiet(?array $quiet, string $timezone, CarbonInterface $at): bool
    {
        $from = $quiet['from'] ?? null;
        $to = $quiet['to'] ?? null;
        if (! is_string($from) || ! is_string($to) || $from === $to) {
            return false;
        }

        $now = $at->copy()->setTimezone($timezone)->format('H:i');

        return $from < $to ? ($now >= $from && $now < $to) : ($now >= $from || $now < $to);
    }
}
