<?php

namespace App\Services\Billing;

use App\Enums\OrganizationStatus;
use App\Exceptions\ApiException;
use App\Models\Camera;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Table;
use App\Models\Venue;
use App\Support\Tenant;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Plan limits and feature flags (docs/06 section 8). During the trial the organization gets the limits of `pro`.
 * A limit of null means "unlimited".
 */
final class PlanLimits
{
    public const TRIAL_PLAN = 'pro';

    public const FALLBACK_PLAN = 'starter';

    /** Days of read-only access after the suspension. */
    public const READ_ONLY_DAYS = 7;

    /** limit key => model counted against it */
    private const COUNTED = [
        'max_venues' => Venue::class,
        'max_cameras' => Camera::class,
        'max_tables' => Table::class,
    ];

    /** The plan whose limits apply right now (trial -> pro, no plan -> starter). */
    public static function effectivePlan(Organization $organization): ?Plan
    {
        $code = $organization->status === OrganizationStatus::Trial ? self::TRIAL_PLAN : null;

        if ($code === null) {
            return $organization->plan ?? Plan::query()->where('code', self::FALLBACK_PLAN)->first();
        }

        return Plan::query()->where('code', $code)->first() ?? $organization->plan;
    }

    /** Limit value for a key: int, or null for unlimited / unknown plan. */
    public static function limit(Organization $organization, string $key): ?int
    {
        $value = self::effectivePlan($organization)?->limits[$key] ?? null;

        return $value === null ? null : (int) $value;
    }

    public static function current(Organization $organization, string $key): int
    {
        $model = self::COUNTED[$key] ?? throw new \InvalidArgumentException("Unknown limit [$key].");

        return Tenant::withoutScope(fn () => $model::query()->where('organization_id', $organization->id)->count());
    }

    /**
     * Throws 402 plan_limit_reached {limit, current} when creating $adding more objects would exceed the limit.
     */
    public static function check(Organization $organization, string $key, int $adding = 1): void
    {
        $limit = self::limit($organization, $key);
        if ($limit === null) {
            return;
        }

        $current = self::current($organization, $key);
        if ($current + $adding > $limit) {
            throw ApiException::planLimitReached(['limit' => $limit, 'current' => $current]);
        }
    }

    public static function hasFeature(Organization $organization, string $feature): bool
    {
        return (bool) (self::effectivePlan($organization)?->limits[$feature] ?? false);
    }

    /** Analytics history depth in days. */
    public static function historyDays(Organization $organization): int
    {
        return (int) (self::effectivePlan($organization)?->limits['history_days'] ?? 30);
    }

    public static function trialExpired(Organization $organization, ?Carbon $now = null): bool
    {
        return $organization->status === OrganizationStatus::Trial
            && $organization->trial_ends_at !== null
            && $organization->trial_ends_at->lte($now ?? now());
    }

    /** Can the organization's edge devices send observations (trial running or active)? */
    public static function isOperational(Organization $organization): bool
    {
        return match ($organization->status) {
            OrganizationStatus::Active => true,
            OrganizationStatus::Trial => ! self::trialExpired($organization),
            default => false,
        };
    }

    /**
     * Until when reads are still allowed for a suspended organization (null: not suspended / not applicable).
     * An expired trial that the daily job has not processed yet counts from `trial_ends_at`.
     */
    public static function readOnlyUntil(Organization $organization): ?CarbonInterface
    {
        $since = match (true) {
            $organization->status === OrganizationStatus::Suspended => $organization->suspended_at ?? $organization->updated_at,
            self::trialExpired($organization) => $organization->trial_ends_at,
            default => null,
        };

        return $since?->copy()->addDays(self::READ_ONLY_DAYS);
    }
}
