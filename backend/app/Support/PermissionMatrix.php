<?php

namespace App\Support;

use App\Enums\Role;
use App\Enums\TableStatus;
use App\Models\Membership;
use App\Models\StaffAssignment;
use App\Models\Table;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Role x action matrix from docs/03-api.md section 3, registered as Gate abilities.
 *
 * Usage: Gate::allows('venue.settings', $venue) / $user->can('table.status', [$table, TableStatus::Serving]).
 * Super admins pass every check (Gate::before). A venue-scoped membership ("своё") only applies to that venue,
 * an organization-wide membership (venue_id NULL) applies to every venue of the organization.
 */
final class PermissionMatrix
{
    private const O = Role::Owner;

    private const M = Role::Manager;

    private const H = Role::Host;

    private const W = Role::Waiter;

    private const I = Role::Installer;

    /** @var array<string, list<Role>> ability => roles allowed (waiter special cases are handled separately) */
    public const ABILITIES = [
        // Organization
        'organization.view' => [self::O],
        'organization.update' => [self::O],
        'organization.plan' => [self::O],
        // Venues
        'venue.create' => [self::O],
        'venue.delete' => [self::O],
        'venue.settings' => [self::O, self::M],        // settings, privacy, zones
        'venue.tables' => [self::O, self::M, self::I], // tables and floor plan
        'venue.devices' => [self::O, self::M, self::I], // cameras, ROI, areas, edge devices
        // Hall
        'hall.view' => [self::O, self::M, self::H, self::W, self::I],
        'table.status' => [self::O, self::M, self::H],  // + waiter special case below
        'events.view' => [self::O, self::M, self::H],   // + waiter: own tables
        'clips.view' => [self::O, self::M],
        // Analytics
        'analytics.view' => [self::O, self::M],
        'analytics.light' => [self::O, self::M, self::H], // occupancy + forecast only
        'analytics.personal' => [self::O, self::M, self::W],
        'analytics.waiters' => [self::O, self::M],
        // Notifications, shifts, team
        'rules.manage' => [self::O, self::M],
        'shifts.manage' => [self::O, self::M, self::H],
        'shifts.own' => [self::O, self::M, self::H, self::W],
        'team.manage' => [self::O, self::M],
        'audit.view' => [self::O],
        'ai_reports.view' => [self::O, self::M],
    ];

    public static function register(): void
    {
        Gate::before(fn (User $user) => $user->is_super_admin ? true : null);

        foreach (self::ABILITIES as $ability => $roles) {
            Gate::define($ability, fn (User $user, ?Model $subject = null) => self::hasRole($user, $roles, $subject));
        }

        // Waiters: only own tables, only ->serving and cleaning->free ("Убрано").
        Gate::define('table.status', function (User $user, Table $table, ?TableStatus $target = null): bool {
            if (self::hasRole($user, self::ABILITIES['table.status'], $table)) {
                return true;
            }
            if (! self::hasRole($user, [self::W], $table) || $target === null) {
                return false;
            }
            $allowed = $target === TableStatus::Serving
                || ($target === TableStatus::Free && $table->status === TableStatus::Cleaning);

            return $allowed && self::hasAssignment($user, $table);
        });

        Gate::define('events.view', function (User $user, ?Model $subject = null): bool {
            if (self::hasRole($user, self::ABILITIES['events.view'], $subject)) {
                return true;
            }

            // A waiter may open the feed; it is filtered to own tables by the controller.
            return self::hasRole($user, [self::W], $subject);
        });

        // Team: owner manages everything, manager only roles up to manager ("≤ M") inside own scope.
        Gate::define('team.manage', function (User $user, ?Model $subject = null, ?Role $target = null): bool {
            if (self::hasRole($user, [self::O], $subject)) {
                return true;
            }

            return self::hasRole($user, [self::M], $subject)
                && ($target === null || $target !== self::O);
        });

        Gate::define('admin', fn (User $user): bool => false); // super admin only, granted by Gate::before
    }

    /**
     * @param  list<Role>  $roles
     */
    public static function hasRole(User $user, array $roles, ?Model $subject = null): bool
    {
        $orgId = Tenant::id();
        if ($orgId === null) {
            return false;
        }

        $venueId = self::venueIdOf($subject);

        $query = $user->memberships()
            ->where('organization_id', $orgId)
            ->whereIn('role', array_map(fn (Role $r) => $r->value, $roles));

        if ($subject !== null) {
            // A subject in a venue: org-wide or that venue's membership. A venue-less subject: org-wide only.
            $venueId === null
                ? $query->whereNull('venue_id')
                : $query->where(fn ($q) => $q->whereNull('venue_id')->orWhere('venue_id', $venueId));
        }

        return $query->exists(); // no subject: any membership with the role in the organization
    }

    /**
     * All roles the user holds for the given venue (org-wide memberships included).
     *
     * @return list<Role>
     */
    public static function rolesFor(User $user, ?int $venueId = null): array
    {
        $orgId = Tenant::id();
        if ($orgId === null) {
            return [];
        }

        return $user->memberships()
            ->where('organization_id', $orgId)
            ->when($venueId !== null, fn ($q) => $q->where(fn ($q2) => $q2->whereNull('venue_id')->orWhere('venue_id', $venueId)))
            ->get()
            ->map(fn (Membership $m) => $m->role)
            ->unique()
            ->values()
            ->all();
    }

    /** True when the user's only role for the venue is waiter (such users see just their own tables). */
    public static function isWaiterOnly(User $user, int $venueId): bool
    {
        $roles = self::rolesFor($user, $venueId);

        return $roles !== [] && collect($roles)->every(fn (Role $r) => $r === Role::Waiter);
    }

    /**
     * Ids of the venue's tables covered by the user's active shift assignments (directly or through a zone).
     *
     * @return list<int>
     */
    public static function ownTableIds(User $user, int $venueId): array
    {
        $assignments = StaffAssignment::query()
            ->where('user_id', $user->id)
            ->whereHas('shift', fn ($q) => $q->whereNull('ended_at')->where('venue_id', $venueId))
            ->get(['table_id', 'zone_id']);

        $tableIds = $assignments->pluck('table_id')->filter()->all();
        $zoneIds = $assignments->pluck('zone_id')->filter()->all();

        return Table::query()
            ->where('venue_id', $venueId)
            ->where(fn ($q) => $q->whereIn('id', $tableIds)->orWhereIn('zone_id', $zoneIds))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public static function venueIdOf(?Model $subject): ?int
    {
        return match (true) {
            $subject === null => null,
            $subject instanceof Venue => $subject->id,
            default => ($subject->getAttribute('venue_id') !== null) ? (int) $subject->getAttribute('venue_id') : null,
        };
    }

    /** True if the user has an active shift assignment covering the table (directly or via its zone). */
    public static function hasAssignment(User $user, Table $table): bool
    {
        return StaffAssignment::query()
            ->where('user_id', $user->id)
            ->whereHas('shift', fn ($q) => $q->whereNull('ended_at')->where('venue_id', $table->venue_id))
            ->where(fn ($q) => $q->where('table_id', $table->id)
                ->when($table->zone_id, fn ($q2) => $q2->orWhere('zone_id', $table->zone_id)))
            ->exists();
    }
}
