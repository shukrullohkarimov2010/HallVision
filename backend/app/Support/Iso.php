<?php

namespace App\Support;

use Carbon\CarbonInterface;

/** ISO-8601 UTC formatting for the API: 2026-11-15T14:03:22Z (docs/03-api.md section 1). */
final class Iso
{
    public static function format(?CarbonInterface $date): ?string
    {
        return $date?->copy()->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /** With milliseconds, for event/observation timestamps. */
    public static function millis(?CarbonInterface $date): ?string
    {
        return $date?->copy()->utc()->format('Y-m-d\TH:i:s.v\Z');
    }
}
