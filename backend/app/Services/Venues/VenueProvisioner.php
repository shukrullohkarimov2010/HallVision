<?php

namespace App\Services\Venues;

use App\Enums\RuleType;
use App\Models\NotificationRule;
use App\Models\Venue;
use App\Support\VenueDefaults;
use Illuminate\Support\Facades\DB;

/** Creates a venue with default settings, privacy, working hours and the 5 default notification rules (06 section 4.1). */
class VenueProvisioner
{
    /** @param  array<string, mixed>  $attributes */
    public function create(array $attributes): Venue
    {
        return DB::transaction(function () use ($attributes): Venue {
            $venue = Venue::create($attributes + [
                'settings' => VenueDefaults::settings(),
                'privacy' => VenueDefaults::privacy(),
                'working_hours' => VenueDefaults::workingHours(),
            ]);

            $this->createDefaultRules($venue);

            return $venue;
        });
    }

    public function createDefaultRules(Venue $venue): void
    {
        $waitThreshold = (int) ($venue->settings['thresholds']['wait_threshold_sec'] ?? 300);

        $rules = [
            ['type' => RuleType::WaitExceeded, 'threshold_seconds' => $waitThreshold, 'repeat_seconds' => 180, 'max_repeats' => 3,
                'recipient_roles' => ['waiter', 'host'], 'escalate_after_seconds' => 600, 'escalate_roles' => ['manager'], 'is_active' => true],
            ['type' => RuleType::CleaningExceeded, 'threshold_seconds' => 600, 'repeat_seconds' => 300, 'max_repeats' => 2,
                'recipient_roles' => ['waiter', 'host'], 'escalate_after_seconds' => null, 'escalate_roles' => [], 'is_active' => true],
            ['type' => RuleType::LongStay, 'threshold_seconds' => 5400, 'repeat_seconds' => null, 'max_repeats' => 0,
                'recipient_roles' => ['host'], 'escalate_after_seconds' => null, 'escalate_roles' => [], 'is_active' => false],
            ['type' => RuleType::DeviceOffline, 'threshold_seconds' => 300, 'repeat_seconds' => null, 'max_repeats' => 0,
                'recipient_roles' => ['manager', 'owner'], 'escalate_after_seconds' => null, 'escalate_roles' => [], 'is_active' => true],
            ['type' => RuleType::CameraOffline, 'threshold_seconds' => 300, 'repeat_seconds' => null, 'max_repeats' => 0,
                'recipient_roles' => ['manager'], 'escalate_after_seconds' => null, 'escalate_roles' => [], 'is_active' => true],
        ];

        foreach ($rules as $rule) {
            NotificationRule::create($rule + ['venue_id' => $venue->id, 'organization_id' => $venue->organization_id]);
        }
    }
}
