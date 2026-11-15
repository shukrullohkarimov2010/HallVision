<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\RuleType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Venues\UpdatePrivacyRequest;
use App\Http\Requests\Venues\UpdateSettingsRequest;
use App\Models\NotificationRule;
use App\Models\Venue;
use App\Services\Audit;
use App\Services\Edge\ConfigVersion;
use App\Support\VenueDefaults;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class VenueSettingsController extends Controller
{
    public function showSettings(Venue $venue): JsonResponse
    {
        Gate::authorize('venue.settings', $venue);

        return response()->json(['data' => $this->settings($venue)]);
    }

    public function updateSettings(UpdateSettingsRequest $request, Venue $venue): JsonResponse
    {
        Gate::authorize('venue.settings', $venue);
        $before = $this->settings($venue);

        DB::transaction(function () use ($request, $venue, $before): void {
            $venue->settings = array_replace_recursive($before, $request->validated());
            $venue->save();

            // The rule keeps wait_threshold for display; the venue settings are the source of truth (06 section 4.1).
            if ($request->has('thresholds.wait_threshold_sec')) {
                NotificationRule::query()->where('venue_id', $venue->id)->where('type', RuleType::WaitExceeded->value)
                    ->whereNull('zone_id')->update(['threshold_seconds' => $venue->settings['thresholds']['wait_threshold_sec']]);
            }
        });

        [$old, $new] = Audit::diff($before, $this->settings($venue));
        if ($new !== []) {
            Audit::log('venue.settings_updated', $venue, $old, $new);
            ConfigVersion::bumpVenue($venue->id);
        }

        return response()->json(['data' => $this->settings($venue)]);
    }

    public function showPrivacy(Venue $venue): JsonResponse
    {
        Gate::authorize('venue.settings', $venue);

        return response()->json(['data' => $this->privacy($venue)]);
    }

    public function updatePrivacy(UpdatePrivacyRequest $request, Venue $venue): JsonResponse
    {
        Gate::authorize('venue.settings', $venue);
        $before = $this->privacy($venue);

        $venue->privacy = array_replace($before, $request->safe()->only(['clips_enabled', 'blur_faces', 'clip_retention_days']));
        $venue->save();

        [$old, $new] = Audit::diff($before, $this->privacy($venue));
        if ($new !== []) {
            // Disabling face blur is explicitly acknowledged by the user: keep that in the trail (06 section 9).
            if (array_key_exists('blur_faces', $new) && $new['blur_faces'] === false) {
                $new['confirm_responsibility'] = true;
            }
            Audit::log('venue.privacy_updated', $venue, $old, $new);
            ConfigVersion::bumpVenue($venue->id);
        }

        return response()->json(['data' => $this->privacy($venue)]);
    }

    /** @return array<string, mixed> */
    private function settings(Venue $venue): array
    {
        return array_replace_recursive(VenueDefaults::settings(), $venue->settings ?? []);
    }

    /** @return array<string, mixed> */
    private function privacy(Venue $venue): array
    {
        return array_replace(VenueDefaults::privacy(), $venue->privacy ?? []);
    }
}
