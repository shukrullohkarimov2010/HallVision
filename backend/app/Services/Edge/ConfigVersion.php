<?php

namespace App\Services\Edge;

use App\Models\EdgeDevice;
use App\Support\Tenant;

/** config_version grows on any change of cameras / ROI / areas / venue settings / table binding (docs/03 section 10). */
final class ConfigVersion
{
    public static function bumpVenue(int $venueId): void
    {
        Tenant::withoutScope(fn () => EdgeDevice::query()->where('venue_id', $venueId)->increment('config_version'));
    }

    public static function bumpDevice(int $edgeDeviceId): void
    {
        Tenant::withoutScope(fn () => EdgeDevice::query()->whereKey($edgeDeviceId)->increment('config_version'));
    }
}
