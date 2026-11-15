<?php

namespace App\Services\Tables;

use App\Models\Venue;
use App\Support\VenueDefaults;

/** Venue thresholds for the state machine, seconds (docs/06 section 1; `venues.settings.thresholds`). */
final class VenueThresholds
{
    public function __construct(
        public readonly int $seatConfirm = 20,
        public readonly int $leaveConfirm = 60,
        public readonly int $freeConfirm = 30,
        public readonly int $serveConfirm = 3,
        public readonly int $waitThreshold = 300,
        public readonly int $cleaningSla = 600,
        public readonly int $longStay = 5400,
        public readonly int $unknownAfter = 45,
        public readonly int $manualHold = 120,
        public readonly bool $useTableware = true,
    ) {}

    public static function fromVenue(Venue $venue): self
    {
        $defaults = VenueDefaults::settings();
        $settings = $venue->settings ?? [];
        $th = ($settings['thresholds'] ?? []) + $defaults['thresholds'];

        return new self(
            seatConfirm: (int) $th['seat_confirm_sec'],
            leaveConfirm: (int) $th['leave_confirm_sec'],
            freeConfirm: (int) $th['free_confirm_sec'],
            serveConfirm: (int) $th['serve_confirm_sec'],
            waitThreshold: (int) $th['wait_threshold_sec'],
            cleaningSla: (int) $th['cleaning_sla_sec'],
            longStay: (int) $th['long_stay_sec'],
            unknownAfter: (int) $th['unknown_after_sec'],
            manualHold: (int) $th['manual_hold_sec'],
            useTableware: (bool) ($settings['use_tableware'] ?? $defaults['use_tableware']),
        );
    }
}
