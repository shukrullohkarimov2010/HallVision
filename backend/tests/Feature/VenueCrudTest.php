<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\EdgeDevice;
use App\Models\Membership;
use App\Models\NotificationRule;
use App\Models\Organization;
use App\Models\Table;
use App\Models\User;
use App\Models\Venue;
use App\Models\Zone;
use App\Services\Venues\VenueProvisioner;
use App\Support\Tenant;

function ctx(Role $role = Role::Owner, ?Venue $venue = null, ?Organization $org = null): array
{
    $org ??= Organization::factory()->create();
    $user = User::factory()->create();
    Membership::factory()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'role' => $role, 'venue_id' => $role === Role::Owner ? null : $venue?->id]);
    app('auth')->forgetGuards();

    return [$org, $user, ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Organization-Id' => (string) $org->id]];
}

function venueIn(Organization $org, array $attrs = []): Venue
{
    return Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $org->id] + $attrs));
}

describe('venues', function () {
    it('creates a venue with defaults and the 5 default notification rules', function () {
        [$org, , $h] = ctx();

        $res = $this->postJson('/api/v1/venues', ['name' => 'Cafe Aidar', 'timezone' => 'Asia/Almaty', 'city' => 'Almaty'], $h)
            ->assertCreated()
            ->assertJsonPath('data.settings.thresholds.wait_threshold_sec', 300)
            ->assertJsonPath('data.privacy.clip_retention_days', 30)
            ->assertJsonPath('data.country', 'KZ');

        $venueId = $res->json('data.id');
        $rules = Tenant::withoutScope(fn () => NotificationRule::where('venue_id', $venueId)->get());
        expect($rules)->toHaveCount(5)
            ->and($rules->pluck('type')->map->value->sort()->values()->all())->toBe(['camera_offline', 'cleaning_exceeded', 'device_offline', 'long_stay', 'wait_exceeded'])
            ->and($rules->firstWhere('type.value', 'wait_exceeded')->only(['threshold_seconds', 'repeat_seconds', 'max_repeats', 'escalate_after_seconds', 'is_active']))
            ->toBe(['threshold_seconds' => 300, 'repeat_seconds' => 180, 'max_repeats' => 3, 'escalate_after_seconds' => 600, 'is_active' => true])
            ->and($rules->firstWhere('type.value', 'long_stay')->is_active)->toBeFalse();
        expect(AuditLog::where('action', 'venue.created')->where('organization_id', $org->id)->exists())->toBeTrue();
    });

    it('validates name, timezone, locale and working hours', function (array $payload, string $field) {
        [, , $h] = ctx();

        $this->postJson('/api/v1/venues', $payload + ['name' => 'Valid', 'timezone' => 'Asia/Almaty'], $h)
            ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')->assertJsonValidationErrorFor($field, 'error.details');
    })->with([
        'short name' => [['name' => 'A'], 'name'],
        'bad timezone' => [['timezone' => 'Mars/Phobos'], 'timezone'],
        'bad locale' => [['locale' => 'de'], 'locale'],
        'bad country' => [['country' => 'KAZ'], 'country'],
        'bad time format' => [['working_hours' => ['mon' => [['10:00', '25:00']]]], 'working_hours.mon.0.1'],
        'from after to' => [['working_hours' => ['mon' => [['23:00', '10:00']]]], 'working_hours.mon.0'],
        'bad weekday' => [['working_hours' => ['funday' => [['10:00', '12:00']]]], 'working_hours.funday'],
    ]);

    it('lists, shows, updates and deletes (soft) with audit', function () {
        [$org, , $h] = ctx();
        $venue = venueIn($org, ['name' => 'Old']);

        $this->getJson('/api/v1/venues', $h)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('meta.per_page', 25);
        $this->getJson("/api/v1/venues/{$venue->id}", $h)->assertOk()->assertJsonPath('data.name', 'Old');
        $this->patchJson("/api/v1/venues/{$venue->id}", ['name' => 'New', 'working_hours' => ['mon' => [], 'tue' => [['09:00', '22:00']]]], $h)
            ->assertOk()->assertJsonPath('data.name', 'New')->assertJsonPath('data.working_hours.mon', []);

        $log = AuditLog::where('action', 'venue.updated')->first();
        expect($log->before['name'])->toBe('Old')->and($log->after['name'])->toBe('New');

        $this->deleteJson("/api/v1/venues/{$venue->id}", [], $h)->assertNoContent();
        $this->getJson("/api/v1/venues/{$venue->id}", $h)->assertNotFound();
        expect(Tenant::withoutScope(fn () => Venue::withTrashed()->find($venue->id)->trashed()))->toBeTrue();
    });

    it('applies the page size cap', function () {
        [$org, , $h] = ctx();
        Tenant::withoutScope(fn () => Venue::factory()->count(3)->create(['organization_id' => $org->id]));

        $this->getJson('/api/v1/venues?per_page=2&page=2', $h)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.last_page', 2);
        $this->getJson('/api/v1/venues?per_page=1000', $h)->assertJsonPath('meta.per_page', 100);
    });

    it('follows the permission matrix and venue scoping', function () {
        [$org, , $ownerH] = ctx();
        $mine = venueIn($org);
        $other = venueIn($org);
        [, , $managerH] = ctx(Role::Manager, $mine, $org);
        [, , $waiterH] = ctx(Role::Waiter, $mine, $org);

        $this->postJson('/api/v1/venues', ['name' => 'Nope', 'timezone' => 'Asia/Almaty'], $managerH)->assertForbidden()->assertJsonPath('error.code', 'forbidden');
        $this->deleteJson("/api/v1/venues/{$mine->id}", [], $managerH)->assertForbidden();
        $this->patchJson("/api/v1/venues/{$mine->id}", ['name' => 'Mgr'], $managerH)->assertOk();
        $this->patchJson("/api/v1/venues/{$other->id}", ['name' => 'Mgr'], $managerH)->assertForbidden();
        $this->patchJson("/api/v1/venues/{$mine->id}", ['name' => 'W'], $waiterH)->assertForbidden();

        $this->getJson('/api/v1/venues', $managerH)->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $mine->id);
        $this->getJson('/api/v1/venues', $ownerH)->assertJsonPath('meta.total', 2);
    });
});

describe('venue settings and privacy', function () {
    it('validates threshold ranges', function (string $key, int $value, bool $valid) {
        [$org, , $h] = ctx();
        $venue = venueIn($org);

        $res = $this->patchJson("/api/v1/venues/{$venue->id}/settings", ['thresholds' => [$key => $value]], $h);
        $valid ? $res->assertOk() : $res->assertStatus(422)->assertJsonValidationErrorFor("thresholds.$key", 'error.details');
    })->with([
        ['seat_confirm_sec', 4, false], ['seat_confirm_sec', 5, true], ['seat_confirm_sec', 120, true], ['seat_confirm_sec', 121, false],
        ['leave_confirm_sec', 14, false], ['leave_confirm_sec', 600, true],
        ['free_confirm_sec', 301, false], ['serve_confirm_sec', 0, false], ['serve_confirm_sec', 30, true],
        ['wait_threshold_sec', 59, false], ['wait_threshold_sec', 1800, true],
        ['cleaning_sla_sec', 3601, false], ['long_stay_sec', 1799, false], ['long_stay_sec', 28800, true],
        ['unknown_after_sec', 14, false], ['manual_hold_sec', 29, false], ['manual_hold_sec', 900, true],
    ]);

    it('deep-merges settings, syncs the wait rule, bumps edge config and audits before/after', function () {
        [$org, , $h] = ctx();
        $venue = venueIn($org);
        $device = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]));
        Tenant::withoutScope(fn () => app(VenueProvisioner::class)->createDefaultRules($venue));

        $this->patchJson("/api/v1/venues/{$venue->id}/settings", ['thresholds' => ['wait_threshold_sec' => 420], 'staff_detection' => ['mode' => 'uniform'], 'use_tableware' => false], $h)
            ->assertOk()
            ->assertJsonPath('data.thresholds.wait_threshold_sec', 420)
            ->assertJsonPath('data.thresholds.seat_confirm_sec', 20)   // untouched keys survive
            ->assertJsonPath('data.staff_detection.mode', 'uniform')
            ->assertJsonPath('data.staff_detection.min_ratio', 0.25)
            ->assertJsonPath('data.use_tableware', false);

        $this->getJson("/api/v1/venues/{$venue->id}/settings", $h)->assertJsonPath('data.thresholds.wait_threshold_sec', 420);
        expect(Tenant::withoutScope(fn () => NotificationRule::where('venue_id', $venue->id)->where('type', 'wait_exceeded')->value('threshold_seconds')))->toBe(420)
            ->and($device->refresh()->config_version)->toBe(2);

        $log = AuditLog::where('action', 'venue.settings_updated')->latest('id')->first();
        expect($log->before['thresholds']['wait_threshold_sec'])->toBe(300)->and($log->after['thresholds']['wait_threshold_sec'])->toBe(420);
    });

    it('rejects an invalid staff detection mode and malformed HSV', function () {
        [$org, , $h] = ctx();
        $venue = venueIn($org);

        $this->patchJson("/api/v1/venues/{$venue->id}/settings", ['staff_detection' => ['mode' => 'magic']], $h)->assertStatus(422);
        $this->patchJson("/api/v1/venues/{$venue->id}/settings", ['staff_detection' => ['uniform_hsv' => ['h' => [0, 200]]]], $h)->assertStatus(422);
    });

    it('requires confirm_responsibility to turn face blur off and audits it', function () {
        [$org, , $h] = ctx();
        $venue = venueIn($org);

        $this->patchJson("/api/v1/venues/{$venue->id}/privacy", ['blur_faces' => false], $h)
            ->assertStatus(422)->assertJsonValidationErrorFor('confirm_responsibility', 'error.details');
        $this->patchJson("/api/v1/venues/{$venue->id}/privacy", ['clip_retention_days' => 6], $h)->assertStatus(422);
        $this->patchJson("/api/v1/venues/{$venue->id}/privacy", ['blur_faces' => false, 'confirm_responsibility' => true, 'clip_retention_days' => 14], $h)
            ->assertOk()->assertJsonPath('data.blur_faces', false)->assertJsonPath('data.clip_retention_days', 14);

        $log = AuditLog::where('action', 'venue.privacy_updated')->first();
        expect($log->after['blur_faces'])->toBeFalse()->and($log->after['confirm_responsibility'])->toBeTrue();
    });
});

describe('zones', function () {
    it('supports CRUD with a per-venue unique name', function () {
        [$org, , $h] = ctx();
        $venue = venueIn($org);
        $other = venueIn($org);

        $id = $this->postJson("/api/v1/venues/{$venue->id}/zones", ['name' => 'Hall', 'type' => 'hall', 'sort' => 1], $h)->assertCreated()->json('data.id');
        $this->postJson("/api/v1/venues/{$venue->id}/zones", ['name' => 'Hall', 'type' => 'bar'], $h)->assertStatus(422)->assertJsonValidationErrorFor('name', 'error.details');
        $this->postJson("/api/v1/venues/{$other->id}/zones", ['name' => 'Hall', 'type' => 'bar'], $h)->assertCreated(); // other venue: fine
        $this->postJson("/api/v1/venues/{$venue->id}/zones", ['name' => 'Roof', 'type' => 'roof'], $h)->assertStatus(422);

        $this->getJson("/api/v1/venues/{$venue->id}/zones", $h)->assertOk()->assertJsonPath('meta.total', 1);
        $this->patchJson("/api/v1/zones/$id", ['name' => 'Terrace', 'type' => 'terrace'], $h)->assertOk()->assertJsonPath('data.type', 'terrace');
        $this->patchJson("/api/v1/zones/$id", ['name' => 'Terrace'], $h)->assertOk(); // unique ignores itself
        $this->deleteJson("/api/v1/zones/$id", [], $h)->assertNoContent();
        expect(AuditLog::whereIn('action', ['zone.created', 'zone.updated', 'zone.deleted'])->count())->toBe(4);
    });
});

describe('tables', function () {
    it('creates tables with validation, unique numbers and zone ownership', function () {
        [$org, , $h] = ctx();
        $venue = venueIn($org);
        $zone = Tenant::withoutScope(fn () => Zone::factory()->create(['venue_id' => $venue->id]));
        $foreignZone = Tenant::withoutScope(fn () => Zone::factory()->create(['venue_id' => venueIn($org)->id]));

        $this->postJson("/api/v1/venues/{$venue->id}/tables", ['number' => 'T01', 'seats' => 4, 'zone_id' => $zone->id, 'layout' => ['x' => 10, 'y' => 20, 'w' => 80, 'h' => 80, 'rotation' => 0]], $h)
            ->assertCreated()
            ->assertJsonPath('data.status', 'unknown')
            ->assertJsonPath('data.timer', null)
            ->assertJsonPath('data.session', null)
            ->assertJsonPath('data.soon_free', false)
            ->assertJsonPath('data.layout.x', 10)
            ->assertJsonStructure(['data' => ['id', 'venue_id', 'zone_id', 'number', 'seats', 'kind', 'status', 'status_since', 'timer', 'session', 'soon_free', 'predicted_free_at', 'layout', 'is_active']]);

        $this->postJson("/api/v1/venues/{$venue->id}/tables", ['number' => 'T01'], $h)->assertStatus(422)->assertJsonValidationErrorFor('number', 'error.details');
        $this->postJson("/api/v1/venues/{$venue->id}/tables", ['number' => 'T02', 'seats' => 31], $h)->assertStatus(422)->assertJsonValidationErrorFor('seats', 'error.details');
        $this->postJson("/api/v1/venues/{$venue->id}/tables", ['number' => 'T02', 'seats' => 0], $h)->assertStatus(422);
        $this->postJson("/api/v1/venues/{$venue->id}/tables", ['number' => str_repeat('9', 17)], $h)->assertStatus(422);
        $this->postJson("/api/v1/venues/{$venue->id}/tables", ['number' => 'T03', 'zone_id' => $foreignZone->id], $h)->assertStatus(422)->assertJsonValidationErrorFor('zone_id', 'error.details');
        $this->postJson("/api/v1/venues/{$venue->id}/tables", ['number' => 'T04', 'layout' => ['x' => 2000, 'y' => 0, 'w' => 10, 'h' => 10]], $h)->assertStatus(422);
        $this->postJson("/api/v1/venues/{$venue->id}/tables", ['number' => 'T05', 'kind' => 'throne'], $h)->assertStatus(422);
    });

    it('updates, filters, soft-deletes (number becomes reusable) and bumps the edge config', function () {
        [$org, , $h] = ctx();
        $venue = venueIn($org);
        $device = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]));
        $t1 = Tenant::withoutScope(fn () => Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id, 'number' => 'A1', 'status' => 'free']));
        Tenant::withoutScope(fn () => Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id, 'number' => 'A2', 'status' => 'serving']));

        $this->getJson("/api/v1/venues/{$venue->id}/tables?status=serving", $h)->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.number', 'A2');
        $this->patchJson("/api/v1/tables/{$t1->id}", ['seats' => 6, 'is_active' => false], $h)->assertOk()->assertJsonPath('data.seats', 6)->assertJsonPath('data.is_active', false);
        expect($device->refresh()->config_version)->toBe(2);

        $this->deleteJson("/api/v1/tables/{$t1->id}", [], $h)->assertNoContent();
        $this->getJson("/api/v1/tables/{$t1->id}", $h)->assertNotFound();
        $this->postJson("/api/v1/venues/{$venue->id}/tables", ['number' => 'A1'], $h)->assertCreated();
    });

    it('saves the floor plan in bulk and rejects tables of another venue', function () {
        [$org, , $h] = ctx();
        $venue = venueIn($org);
        $t1 = Tenant::withoutScope(fn () => Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]));
        $t2 = Tenant::withoutScope(fn () => Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]));
        $foreign = Tenant::withoutScope(fn () => Table::factory()->create(['venue_id' => venueIn($org)->id, 'organization_id' => $org->id]));

        $this->postJson("/api/v1/venues/{$venue->id}/tables/bulk-layout", [
            ['id' => $t1->id, 'layout' => ['x' => 100, 'y' => 200, 'w' => 80, 'h' => 80, 'rotation' => 45]],
            ['id' => $t2->id, 'layout' => ['x' => 300, 'y' => 200, 'w' => 120, 'h' => 60, 'rotation' => 0]],
        ], $h)->assertOk();

        expect($t1->refresh()->layout)->toMatchArray(['x' => 100, 'y' => 200, 'rotation' => 45])
            ->and($t2->refresh()->layout['w'])->toBe(120);

        $this->postJson("/api/v1/venues/{$venue->id}/tables/bulk-layout", [['id' => $foreign->id, 'layout' => ['x' => 1, 'y' => 1, 'w' => 1, 'h' => 1]]], $h)->assertStatus(422);
        $this->postJson("/api/v1/venues/{$venue->id}/tables/bulk-layout", [], $h)->assertStatus(422);
    });

    it('lets installers manage tables but not zones; hosts only read', function () {
        [$org] = ctx();
        $venue = venueIn($org);
        [, , $installerH] = ctx(Role::Installer, $venue, $org);
        [, , $hostH] = ctx(Role::Host, $venue, $org);

        $this->postJson("/api/v1/venues/{$venue->id}/tables", ['number' => 'I1'], $installerH)->assertCreated();
        $this->postJson("/api/v1/venues/{$venue->id}/zones", ['name' => 'Z', 'type' => 'hall'], $installerH)->assertForbidden();
        $this->postJson("/api/v1/venues/{$venue->id}/tables", ['number' => 'H1'], $hostH)->assertForbidden();
        $this->getJson("/api/v1/venues/{$venue->id}/tables", $hostH)->assertOk();
    });
});

describe('organization', function () {
    it('is visible and editable by the owner only', function () {
        [$org, , $ownerH] = ctx();
        $venue = venueIn($org);
        [, , $managerH] = ctx(Role::Manager, $venue, $org);

        $this->getJson('/api/v1/organization', $ownerH)->assertOk()->assertJsonPath('data.id', $org->id)->assertJsonStructure(['data' => ['name', 'slug', 'status', 'plan', 'trial_ends_at', 'settings']]);
        $this->patchJson('/api/v1/organization', ['name' => 'Renamed', 'settings' => ['currency' => 'KZT']], $ownerH)->assertOk()->assertJsonPath('data.name', 'Renamed');
        $this->patchJson('/api/v1/organization', ['name' => 'X'], $ownerH)->assertStatus(422);
        $this->getJson('/api/v1/organization', $managerH)->assertForbidden();
        $this->patchJson('/api/v1/organization', ['name' => 'Hack'], $managerH)->assertForbidden();
        expect(AuditLog::where('action', 'organization.updated')->exists())->toBeTrue();
    });
});
