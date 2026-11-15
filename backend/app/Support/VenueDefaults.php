<?php

namespace App\Support;

/** Default venue configuration (docs/02-database.md section 3, docs/06-business-logic.md section 1). */
final class VenueDefaults
{
    /** @return array<string, mixed> */
    public static function settings(): array
    {
        return [
            'thresholds' => [
                'seat_confirm_sec' => 20,
                'leave_confirm_sec' => 60,
                'free_confirm_sec' => 30,
                'serve_confirm_sec' => 3,
                'wait_threshold_sec' => 300,
                'cleaning_sla_sec' => 600,
                'long_stay_sec' => 5400,
                'unknown_after_sec' => 45,
                'manual_hold_sec' => 120,
            ],
            'staff_detection' => [
                'mode' => 'both',
                'uniform_hsv' => ['h' => [0, 179], 's' => [0, 255], 'v' => [0, 255]],
                'min_ratio' => 0.25,
            ],
            'use_tableware' => true,
            'notifications' => ['quiet_hours' => null],
        ];
    }

    /** @return array<string, mixed> */
    public static function privacy(): array
    {
        return ['clips_enabled' => true, 'blur_faces' => true, 'clip_retention_days' => 30];
    }

    /** @return array<string, list<list<string>>> */
    public static function workingHours(): array
    {
        $day = [['10:00', '23:00']];

        return ['mon' => $day, 'tue' => $day, 'wed' => $day, 'thu' => $day, 'fri' => $day, 'sat' => $day, 'sun' => $day];
    }

    /** @return array<string, mixed> */
    public static function layout(): array
    {
        return ['x' => 0, 'y' => 0, 'w' => 80, 'h' => 80, 'rotation' => 0];
    }
}
