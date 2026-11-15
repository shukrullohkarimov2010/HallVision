<?php

use App\Enums\Role;
use App\Enums\TableStatus;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Shift;
use App\Models\StaffAssignment;
use App\Models\Table;
use App\Models\User;
use App\Models\Venue;
use App\Models\Zone;
use App\Support\Tenant;
use Illuminate\Support\Facades\Gate;

/**
 * Role x action matrix of docs/03-api.md section 3. Letters = roles allowed:
 * O owner, M manager, H host, W waiter, I installer. SA (super admin) always passes.
 * Written independently from PermissionMatrix::ABILITIES so a drift in either is caught.
 */
const EXPECTED = [
    'organization.view' => 'O', 'organization.update' => 'O', 'organization.plan' => 'O',
    'venue.create' => 'O', 'venue.delete' => 'O',
    'venue.settings' => 'OM', 'venue.tables' => 'OMI', 'venue.devices' => 'OMI',
    'hall.view' => 'OMHWI',
    'table.status' => 'OMH',
    'events.view' => 'OMHW',
    'clips.view' => 'OM',
    'analytics.view' => 'OM', 'analytics.light' => 'OMH', 'analytics.personal' => 'OMW', 'analytics.waiters' => 'OM',
    'rules.manage' => 'OM',
    'shifts.manage' => 'OMH', 'shifts.own' => 'OMHW',
    'team.manage' => 'OM',
    'audit.view' => 'O',
    'ai_reports.view' => 'OM',
];

const LETTER = ['O' => Role::Owner, 'M' => Role::Manager, 'H' => Role::Host, 'W' => Role::Waiter, 'I' => Role::Installer];

function world(): array
{
    $org = Organization::factory()->create();
    Tenant::set($org->id);
    $venue = Venue::factory()->create(['organization_id' => $org->id]);
    $other = Venue::factory()->create(['organization_id' => $org->id]);
    $zone = Zone::factory()->create(['venue_id' => $venue->id]);
    $table = Table::factory()->create(['venue_id' => $venue->id, 'zone_id' => $zone->id, 'status' => TableStatus::Cleaning]);

    return [$org, $venue, $other, $zone, $table];
}

function member(Organization $org, Role $role, ?Venue $venue = null): User
{
    $user = User::factory()->create();
    Membership::factory()->create([
        'user_id' => $user->id, 'organization_id' => $org->id,
        'venue_id' => $role === Role::Owner ? null : $venue?->id, 'role' => $role,
    ]);

    return $user;
}

$cases = [];
foreach (EXPECTED as $ability => $letters) {
    foreach (LETTER as $letter => $role) {
        $cases["$ability / {$role->value}"] = [$ability, $role, str_contains($letters, $letter)];
    }
}

it('matches the permission matrix for organization-wide roles', function (string $ability, Role $role, bool $expected) {
    [$org, $venue, , , $table] = world();
    $user = member($org, $role); // venue null = whole organization (owner is always org-wide)
    $subject = $ability === 'table.status' ? $table : $venue;

    expect(Gate::forUser($user)->allows($ability, [$subject]))->toBe($expected);
})->with($cases);

it('lets a super admin do everything, including admin-only actions', function () {
    [, $venue] = world();
    $admin = User::factory()->superAdmin()->create();

    foreach (array_keys(EXPECTED) as $ability) {
        expect(Gate::forUser($admin)->allows($ability, [$venue]))->toBeTrue($ability);
    }
    expect(Gate::forUser($admin)->allows('admin'))->toBeTrue();
});

it('denies the admin ability to everyone else', function () {
    [$org] = world();
    foreach (Role::cases() as $role) {
        expect(Gate::forUser(member($org, $role))->allows('admin'))->toBeFalse();
    }
});

it('limits venue-scoped memberships ("своё") to their own venue', function () {
    [$org, $venue, $other] = world();
    $manager = member($org, Role::Manager, $venue);
    $installer = member($org, Role::Installer, $venue);

    expect(Gate::forUser($manager)->allows('venue.settings', [$venue]))->toBeTrue()
        ->and(Gate::forUser($manager)->allows('venue.settings', [$other]))->toBeFalse()
        ->and(Gate::forUser($installer)->allows('venue.devices', [$venue]))->toBeTrue()
        ->and(Gate::forUser($installer)->allows('venue.devices', [$other]))->toBeFalse()
        ->and(Gate::forUser($installer)->allows('venue.settings', [$venue]))->toBeFalse();
});

it('denies other organizations entirely', function () {
    [, $venue] = world();
    $foreignOrg = Organization::factory()->create();
    $foreignOwner = member($foreignOrg, Role::Owner);

    expect(Gate::forUser($foreignOwner)->allows('venue.settings', [$venue]))->toBeFalse()
        ->and(Gate::forUser($foreignOwner)->allows('audit.view'))->toBeFalse();
});

it('lets waiters change only own tables, only to serving or cleaning->free', function () {
    [$org, $venue, , $zone, $table] = world(); // table is in status cleaning
    $waiter = member($org, Role::Waiter, $venue);
    $can = fn (TableStatus $to, ?Table $t = null) => Gate::forUser($waiter)->allows('table.status', [$t ?? $table, $to]);

    // no assignment yet -> nothing
    expect($can(TableStatus::Serving))->toBeFalse();

    $shift = Shift::create(['organization_id' => $org->id, 'venue_id' => $venue->id, 'user_id' => $waiter->id, 'started_at' => now()]);
    StaffAssignment::create(['organization_id' => $org->id, 'shift_id' => $shift->id, 'user_id' => $waiter->id, 'zone_id' => $zone->id]);

    expect($can(TableStatus::Serving))->toBeTrue()
        ->and($can(TableStatus::Free))->toBeTrue()          // "Убрано": cleaning -> free
        ->and($can(TableStatus::Cleaning))->toBeFalse()
        ->and($can(TableStatus::Reserved))->toBeFalse();

    $table->forceFill(['status' => TableStatus::Seated])->save();
    expect($can(TableStatus::Free, $table->refresh()))->toBeFalse(); // free only from cleaning

    $foreignTable = Table::factory()->create(['venue_id' => $venue->id, 'status' => TableStatus::Cleaning]); // outside the zone
    expect($can(TableStatus::Serving, $foreignTable))->toBeFalse();

    $shift->update(['ended_at' => now()]);
    expect($can(TableStatus::Serving, $table))->toBeFalse(); // ended shift = no assignment
});

it('lets a manager invite up to manager level but never an owner', function () {
    [$org, $venue] = world();
    $owner = member($org, Role::Owner);
    $manager = member($org, Role::Manager, $venue);

    expect(Gate::forUser($manager)->allows('team.manage', [$venue, Role::Waiter]))->toBeTrue()
        ->and(Gate::forUser($manager)->allows('team.manage', [$venue, Role::Manager]))->toBeTrue()
        ->and(Gate::forUser($manager)->allows('team.manage', [$venue, Role::Owner]))->toBeFalse()
        ->and(Gate::forUser($owner)->allows('team.manage', [$venue, Role::Owner]))->toBeTrue();
});
