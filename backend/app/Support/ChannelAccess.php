<?php

namespace App\Support;

use App\Models\User;
use App\Models\Venue;
use Illuminate\Support\Facades\Gate;

/** Authorization of private WebSocket channels: the same permission matrix as the REST API (docs/03 section 11). */
final class ChannelAccess
{
    /**
     * May the user listen to a venue channel? The venue must belong to the organization of the channel name; the
     * ability is one of PermissionMatrix::ABILITIES (hall.view for tables, rules.manage for alerts).
     */
    public static function venue(User $user, int $organizationId, int $venueId, string $ability): bool
    {
        return (bool) Tenant::runAs($organizationId, function () use ($user, $venueId, $ability): bool {
            $venue = Venue::query()->find($venueId); // the tenant scope hides venues of other organizations

            return $venue !== null && Gate::forUser($user)->allows($ability, $venue);
        });
    }
}
