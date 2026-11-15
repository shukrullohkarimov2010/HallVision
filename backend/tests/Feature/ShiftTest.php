<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Shift;
use App\Models\StaffAssignment;
use App\Models\Table;
use App\Models\User;
use App\Models\Venue;
use App\Models\Zone;
use App\Services\Notifications\RecipientResolver;
use App\Support\Tenant;

/** @return array{0: Organization, 1: Venue} */
function shWorld(): array
{
    $org = Organization::factory()->create(['status' => 'active']);

    return [$org, Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $org->id]))];
}

/** @return array{0: User, 1: array<string, string>} */
function shUser(Organization $org, Role $role, ?Venue $venue = null): array
{
    $user = User::factory()->create();
    Membership::factory()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'role' => $role, 'venue_id' => $role === Role::Owner ? null : $venue?->id]);

    return [$user, ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Organization-Id' => (string) $org->id]];
}

function shOnShift(User $user, Venue $venue, array $targets = []): Shift
{
    return Tenant::withoutScope(function () use ($user, $venue, $targets) {
        $shift = Shift::create(['organization_id' => $venue->organization_id, 'venue_id' => $venue->id, 'user_id' => $user->id, 'started_at' => now()->subHour()]);
        foreach ($targets as $target) {
            StaffAssignment::create(['organization_id' => $venue->organization_id, 'shift_id' => $shift->id, 'user_id' => $user->id] + $target);
        }

        return $shift;
    });
}

describe('shift start / end', function () {
    it('lets a waiter start and end their own shift', function () {
        [$org, $venue] = shWorld();
        [$waiter, $w] = shUser($org, Role::Waiter, $venue);

        $res = $this->postJson("/api/v1/venues/{$venue->id}/shifts/start", [], $w)->assertCreated()
            ->assertJsonPath('data.user.id', $waiter->id)->assertJsonPath('data.is_active', true)->assertJsonPath('data.ended_at', null)->assertJsonPath('data.assignments', []);
        expect($res->json('data.started_at'))->toMatch('/Z$/');

        $this->postJson("/api/v1/venues/{$venue->id}/shifts/start", [], $w)->assertStatus(409)->assertJsonPath('error.code', 'conflict');
        $this->postJson('/api/v1/shifts/'.$res->json('data.id').'/end', [], $w)->assertOk()->assertJsonPath('data.is_active', false);
        $this->postJson('/api/v1/shifts/'.$res->json('data.id').'/end', [], $w)->assertStatus(409);
        $this->postJson("/api/v1/venues/{$venue->id}/shifts/start", [], $w)->assertCreated(); // a new one after the end

        expect(AuditLog::withoutGlobalScopes()->whereIn('action', ['shift.started', 'shift.ended'])->where('organization_id', $org->id)->count())->toBe(3);
    });

    it('lets a manager or host start and end shifts for other people, not a waiter', function () {
        [$org, $venue] = shWorld();
        [$waiter, $w] = shUser($org, Role::Waiter, $venue);
        [$other, $o] = shUser($org, Role::Waiter, $venue);
        [, $manager] = shUser($org, Role::Manager, $venue);
        [, $host] = shUser($org, Role::Host, $venue);

        $this->postJson("/api/v1/venues/{$venue->id}/shifts/start", ['user_id' => $other->id], $w)->assertForbidden();
        $id = $this->postJson("/api/v1/venues/{$venue->id}/shifts/start", ['user_id' => $waiter->id], $manager)->assertCreated()->assertJsonPath('data.user.id', $waiter->id)->json('data.id');
        $this->postJson("/api/v1/shifts/$id/end", [], $o)->assertForbidden(); // somebody else's shift
        $this->postJson("/api/v1/shifts/$id/end", [], $host)->assertOk();
    });

    it('refuses people who do not work in the venue and installers', function () {
        [$org, $venue] = shWorld();
        $elsewhere = Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $org->id]));
        [$stranger] = shUser($org, Role::Waiter, $elsewhere);
        [$foreign] = shUser(Organization::factory()->create(), Role::Waiter);
        [, $manager] = shUser($org, Role::Manager, $venue);
        [, $installer] = shUser($org, Role::Installer, $venue);

        foreach ([$stranger->id, $foreign->id, 999999] as $id) {
            $this->postJson("/api/v1/venues/{$venue->id}/shifts/start", ['user_id' => $id], $manager)->assertStatus(422)->assertJsonValidationErrorFor('user_id', 'error.details');
        }
        $this->postJson("/api/v1/venues/{$venue->id}/shifts/start", [], $installer)->assertForbidden();
    });

    it('lists shifts: staff see all, a waiter only their own; filters by active', function () {
        [$org, $venue] = shWorld();
        [$a, $ha] = shUser($org, Role::Waiter, $venue);
        [$b] = shUser($org, Role::Waiter, $venue);
        [, $manager] = shUser($org, Role::Manager, $venue);
        $active = shOnShift($a, $venue);
        $old = shOnShift($b, $venue);
        $old->forceFill(['started_at' => now()->subHours(3), 'ended_at' => now()->subMinutes(5)])->save();
        shOnShift($b, Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $org->id]))); // another venue

        $ids = fn (array $h, string $qs = '') => collect($this->getJson("/api/v1/venues/{$venue->id}/shifts$qs", $h)->assertOk()->json('data'))->pluck('id')->all();

        expect($ids($manager))->toBe([$active->id, $old->id])->and($ids($manager, '?active=1'))->toBe([$active->id])
            ->and($ids($manager, '?user_id='.$b->id))->toBe([$old->id])->and($ids($ha))->toBe([$active->id]);
    });
});

describe('PUT /shifts/{id}/assignments', function () {
    it('replaces the assignments of a running shift', function () {
        [$org, $venue] = shWorld();
        [$waiter] = shUser($org, Role::Waiter, $venue);
        [, $manager] = shUser($org, Role::Manager, $venue);
        $zone = Tenant::withoutScope(fn () => Zone::factory()->create(['venue_id' => $venue->id]));
        [$t1, $t2] = Tenant::withoutScope(fn () => [Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]), Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id])]);
        $shift = shOnShift($waiter, $venue);

        $res = $this->putJson("/api/v1/shifts/{$shift->id}/assignments", [['user_id' => $waiter->id, 'zone_id' => $zone->id], ['table_id' => $t1->id]], $manager)->assertOk()->assertJsonCount(2, 'data');
        expect(collect($res->json('data'))->map(fn ($a) => [$a['zone_id'], $a['table_id']])->all())->toBe([[$zone->id, null], [null, $t1->id]]);

        $this->putJson("/api/v1/shifts/{$shift->id}/assignments", [['table_id' => $t2->id], ['table_id' => $t2->id]], $manager)->assertOk()->assertJsonCount(1, 'data'); // duplicates collapse
        expect(StaffAssignment::withoutGlobalScopes()->where('shift_id', $shift->id)->pluck('table_id')->all())->toBe([$t2->id]);
        $this->getJson("/api/v1/venues/{$venue->id}/shifts?active=1", $manager)->assertJsonPath('data.0.assignments.0.table_id', $t2->id);

        $this->putJson("/api/v1/shifts/{$shift->id}/assignments", [], $manager)->assertOk()->assertJsonCount(0, 'data');
        expect(StaffAssignment::withoutGlobalScopes()->where('shift_id', $shift->id)->count())->toBe(0)
            ->and(AuditLog::withoutGlobalScopes()->where('action', 'shift.assignments_updated')->count())->toBe(3);
    });

    it('also accepts the body under "items"', function () {
        [$org, $venue] = shWorld();
        [$waiter] = shUser($org, Role::Waiter, $venue);
        [, $manager] = shUser($org, Role::Manager, $venue);
        $table = Tenant::withoutScope(fn () => Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]));
        $shift = shOnShift($waiter, $venue);

        $this->putJson("/api/v1/shifts/{$shift->id}/assignments", ['items' => [['table_id' => $table->id]]], $manager)->assertOk()->assertJsonCount(1, 'data');
    });

    it('validates targets, ownership and the state of the shift', function () {
        [$org, $venue] = shWorld();
        [$waiter, $w] = shUser($org, Role::Waiter, $venue);
        [$other] = shUser($org, Role::Waiter, $venue);
        [, $manager] = shUser($org, Role::Manager, $venue);
        $otherVenue = Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $org->id]));
        $foreignZone = Tenant::withoutScope(fn () => Zone::factory()->create(['venue_id' => $otherVenue->id]));
        $foreignTable = Tenant::withoutScope(fn () => Table::factory()->create(['venue_id' => $otherVenue->id, 'organization_id' => $org->id]));
        $deleted = Tenant::withoutScope(fn () => Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]));
        $deleted->delete();
        $shift = shOnShift($waiter, $venue);
        $url = "/api/v1/shifts/{$shift->id}/assignments";

        $this->putJson($url, [[]], $manager)->assertStatus(422);                                       // neither zone nor table
        $this->putJson($url, [['zone_id' => $foreignZone->id]], $manager)->assertStatus(422);
        $this->putJson($url, [['table_id' => $foreignTable->id]], $manager)->assertStatus(422);
        $this->putJson($url, [['table_id' => $deleted->id]], $manager)->assertStatus(422);
        $this->putJson($url, [['user_id' => $other->id, 'table_id' => $deleted->id]], $manager)->assertStatus(422); // not the shift's person
        $this->putJson($url, [['zone_id' => 'abc']], $manager)->assertStatus(422);
        $this->putJson($url, array_fill(0, 101, ['zone_id' => 1]), $manager)->assertStatus(422);
        $this->putJson($url, [], $w)->assertForbidden();                                               // waiters cannot assign themselves

        $shift->forceFill(['ended_at' => now()])->save();
        $this->putJson($url, [], $manager)->assertStatus(409);
        expect(StaffAssignment::withoutGlobalScopes()->count())->toBe(0);
    });
});

describe('RecipientResolver (docs/06 section 4.2 chain a-e)', function () {
    /** @return array{0: Venue, 1: Table, 2: Zone} */
    function rrSetup(): array
    {
        [$org, $venue] = shWorld();
        $zone = Tenant::withoutScope(fn () => Zone::factory()->create(['venue_id' => $venue->id]));
        $table = Tenant::withoutScope(fn () => Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id, 'zone_id' => $zone->id]));

        return [$venue, $table, $zone];
    }

    function rrResolve(Venue $venue, ?Table $table, array $roles, array $escalate = ['manager']): array
    {
        $r = app(RecipientResolver::class)->resolve($venue, $table, $roles, $escalate);

        return ['ids' => $r['users']->pluck('id')->all(), 'via' => $r['via']];
    }

    it('a) takes the waiters assigned to the table itself', function () {
        [$venue, $table, $zone] = rrSetup();
        [$direct] = shUser($venue->organization, Role::Waiter, $venue);
        [$zoned] = shUser($venue->organization, Role::Waiter, $venue);
        [$free] = shUser($venue->organization, Role::Waiter, $venue);
        shOnShift($direct, $venue, [['table_id' => $table->id]]);
        shOnShift($zoned, $venue, [['zone_id' => $zone->id]]);
        shOnShift($free, $venue);

        expect(rrResolve($venue, $table, ['waiter']))->toBe(['ids' => [$direct->id], 'via' => ['table']]);
    });

    it('b) falls back to the waiters of the zone', function () {
        [$venue, $table, $zone] = rrSetup();
        [$zoned] = shUser($venue->organization, Role::Waiter, $venue);
        [$elsewhere] = shUser($venue->organization, Role::Waiter, $venue);
        [$free] = shUser($venue->organization, Role::Waiter, $venue);
        $otherTable = Tenant::withoutScope(fn () => Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $venue->organization_id]));
        shOnShift($zoned, $venue, [['zone_id' => $zone->id]]);
        shOnShift($elsewhere, $venue, [['table_id' => $otherTable->id]]);
        shOnShift($free, $venue);

        expect(rrResolve($venue, $table, ['waiter']))->toBe(['ids' => [$zoned->id], 'via' => ['zone']]);
    });

    it('c) falls back to every waiter on a shift in the venue', function () {
        [$venue, $table] = rrSetup();
        [$a] = shUser($venue->organization, Role::Waiter, $venue);
        [$b] = shUser($venue->organization, Role::Waiter, $venue);
        [$offDuty] = shUser($venue->organization, Role::Waiter, $venue);
        shOnShift($a, $venue);
        shOnShift($b, $venue);

        expect(rrResolve($venue, $table, ['waiter']))->toBe(['ids' => [$a->id, $b->id], 'via' => ['venue']])
            ->and(rrResolve($venue, null, ['waiter']))->toBe(['ids' => [$a->id, $b->id], 'via' => ['venue']]); // an alert without a table (device offline)
    });

    it('d) adds hosts on a shift when the rule includes the host role', function () {
        [$venue, $table] = rrSetup();
        [$waiter] = shUser($venue->organization, Role::Waiter, $venue);
        [$host] = shUser($venue->organization, Role::Host, $venue);
        [$offDutyHost] = shUser($venue->organization, Role::Host, $venue);
        shOnShift($waiter, $venue, [['table_id' => $table->id]]);
        shOnShift($host, $venue);

        expect(rrResolve($venue, $table, ['waiter', 'host']))->toBe(['ids' => [$waiter->id, $host->id], 'via' => ['table', 'host']])
            ->and(rrResolve($venue, $table, ['waiter']))->toBe(['ids' => [$waiter->id], 'via' => ['table']])
            ->and(rrResolve($venue, $table, ['host']))->toBe(['ids' => [$host->id], 'via' => ['host']]);
    });

    it('e) escalates to managers at once when nobody is on shift', function () {
        [$venue, $table] = rrSetup();
        [$manager] = shUser($venue->organization, Role::Manager, $venue);
        [$orgWideManager] = shUser($venue->organization, Role::Manager);
        [$otherVenueManager] = shUser($venue->organization, Role::Manager, Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $venue->organization_id])));
        [$waiter] = shUser($venue->organization, Role::Waiter, $venue); // exists but is not on shift

        $r = rrResolve($venue, $table, ['waiter', 'host']);

        expect($r['via'])->toBe(['escalation'])->and($r['ids'])->toBe([$manager->id, $orgWideManager->id])->and($r['ids'])->not->toContain($otherVenueManager->id);
        expect(rrResolve($venue, $table, ['waiter'], ['owner']))->toBe(['ids' => [], 'via' => []]); // no owner exists, nobody to tell
    });

    it('ignores finished shifts, shifts of other venues and people who are no longer waiters', function () {
        [$venue, $table] = rrSetup();
        $otherVenue = Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $venue->organization_id]));
        [$ended] = shUser($venue->organization, Role::Waiter, $venue);
        [$elsewhere] = shUser($venue->organization, Role::Waiter, $otherVenue);
        [$demoted] = shUser($venue->organization, Role::Host, $venue);
        shOnShift($ended, $venue, [['table_id' => $table->id]])->forceFill(['ended_at' => now()->subMinute()])->save();
        shOnShift($elsewhere, $otherVenue, [['table_id' => $table->id]]);
        shOnShift($demoted, $venue, [['table_id' => $table->id]]); // has a shift but only the host role
        [$manager] = shUser($venue->organization, Role::Manager, $venue);

        expect(rrResolve($venue, $table, ['waiter']))->toBe(['ids' => [$manager->id], 'via' => ['escalation']]);
    });

    it('takes managers and owners listed in the recipient roles without a shift (device_offline)', function () {
        [$venue] = rrSetup();
        [$manager] = shUser($venue->organization, Role::Manager, $venue);
        [$owner] = shUser($venue->organization, Role::Owner);

        expect(rrResolve($venue, null, ['manager', 'owner']))->toBe(['ids' => [$manager->id, $owner->id], 'via' => ['manager', 'owner']]);
    });
});
