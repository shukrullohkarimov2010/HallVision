<?php

namespace App\Services\Notifications;

use App\Enums\Role;
use App\Models\Membership;
use App\Models\Shift;
use App\Models\StaffAssignment;
use App\Models\Table;
use App\Models\User;
use App\Models\Venue;
use App\Support\Tenant;
use Illuminate\Support\Collection;

/**
 * Who gets an alert about a table (docs/06 section 4.2, step 2):
 *   a) waiters on an active shift assigned to this table;
 *   b) else waiters assigned to the table's zone;
 *   c) else all waiters on an active shift in the venue;
 *   d) plus hosts on an active shift when `host` is among the rule's recipient roles;
 *   e) nobody at all -> the escalation roles (managers) right away.
 * Managers and owners listed among the recipient roles are people without shifts: membership is enough.
 */
final class RecipientResolver
{
    public const VIA_TABLE = 'table';

    public const VIA_ZONE = 'zone';

    public const VIA_VENUE = 'venue';

    public const VIA_ESCALATION = 'escalation';

    /**
     * @param  list<string>  $recipientRoles  roles of the rule (`recipient_roles`)
     * @param  list<string>  $escalateRoles  used only when nobody else is found
     * @return array{users: Collection<int, User>, via: array<int, string>} `via` tells which steps contributed (for logs / tests)
     */
    public function resolve(Venue $venue, ?Table $table, array $recipientRoles, array $escalateRoles = ['manager']): array
    {
        return Tenant::withoutScope(function () use ($venue, $table, $recipientRoles, $escalateRoles): array {
            $ids = [];
            $via = [];
            $add = function (iterable $userIds, string $how) use (&$ids, &$via): void {
                $before = count($ids);
                foreach ($userIds as $id) {
                    $ids[(int) $id] = true;
                }
                if (count($ids) > $before) {
                    $via[] = $how;
                }
            };

            if (in_array(Role::Waiter->value, $recipientRoles, true)) {
                $waiters = $this->usersWithRole($venue, Role::Waiter)->all();
                $onShift = array_values(array_intersect($this->activeShiftUserIds($venue), $waiters));

                $assigned = $table ? $this->assignedTo($venue, $onShift, tableId: $table->id) : [];
                if ($assigned !== []) {
                    $add($assigned, self::VIA_TABLE);
                } else {
                    $zoned = $table?->zone_id ? $this->assignedTo($venue, $onShift, zoneId: $table->zone_id) : [];
                    $add($zoned !== [] ? $zoned : $onShift, $zoned !== [] ? self::VIA_ZONE : self::VIA_VENUE);
                }
            }

            if (in_array(Role::Host->value, $recipientRoles, true)) {
                $hosts = $this->usersWithRole($venue, Role::Host)->all();
                $add(array_intersect($this->activeShiftUserIds($venue), $hosts), Role::Host->value);
            }

            foreach ([Role::Manager, Role::Owner] as $role) {
                if (in_array($role->value, $recipientRoles, true)) {
                    $add($this->usersWithRole($venue, $role), $role->value);
                }
            }

            if ($ids === []) { // e) nobody found: managers at once
                foreach ($escalateRoles as $role) {
                    $enum = Role::tryFrom($role);
                    if ($enum !== null) {
                        $add($this->usersWithRole($venue, $enum), self::VIA_ESCALATION);
                    }
                }
            }

            return [
                'users' => $ids === [] ? new Collection : User::query()->whereIn('id', array_keys($ids))->orderBy('id')->get(),
                'via' => $via,
            ];
        });
    }

    /**
     * Users holding the role for the venue (organization-wide or in this venue).
     *
     * @return Collection<int, int> user ids
     */
    public function usersWithRole(Venue $venue, Role $role): Collection
    {
        return Tenant::withoutScope(fn () => Membership::query()
            ->where('organization_id', $venue->organization_id)
            ->where('role', $role->value)
            ->where(fn ($q) => $q->whereNull('venue_id')->orWhere('venue_id', $venue->id))
            ->pluck('user_id')->unique()->values());
    }

    /** @return list<int> users with a running shift in the venue */
    public function activeShiftUserIds(Venue $venue): array
    {
        return Tenant::withoutScope(fn () => Shift::query()
            ->where('venue_id', $venue->id)->whereNull('ended_at')
            ->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
    }

    /**
     * Of the given users, those who have an assignment on the table / zone in an active shift.
     *
     * @param  list<int>  $userIds
     * @return list<int>
     */
    private function assignedTo(Venue $venue, array $userIds, ?int $tableId = null, ?int $zoneId = null): array
    {
        if ($userIds === []) {
            return [];
        }

        return Tenant::withoutScope(fn () => StaffAssignment::query()
            ->whereIn('user_id', $userIds)
            ->whereHas('shift', fn ($q) => $q->where('venue_id', $venue->id)->whereNull('ended_at'))
            ->when($tableId !== null, fn ($q) => $q->where('table_id', $tableId))
            ->when($zoneId !== null, fn ($q) => $q->where('zone_id', $zoneId))
            ->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
    }
}
