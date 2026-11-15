<?php

use App\Enums\EventSource;
use App\Enums\EventType;
use App\Enums\Role;
use App\Enums\TableStatus;
use App\Models\AuditLog;
use App\Models\Camera;
use App\Models\Clip;
use App\Models\EdgeDevice;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Shift;
use App\Models\StaffAssignment;
use App\Models\Table;
use App\Models\TableEvent;
use App\Models\TableSession;
use App\Models\User;
use App\Models\Venue;
use App\Models\Zone;
use App\Services\Edge\DeviceActivation;
use App\Support\Tenant;
use App\Support\VenueDefaults;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/** @return array{0: Organization, 1: Venue, 2: Camera, 3: array<string, string>} org, venue, camera, edge headers */
function hallWorld(): array
{
    $org = Organization::factory()->create(['status' => 'active']);
    $venue = Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $org->id, 'settings' => VenueDefaults::settings(), 'privacy' => VenueDefaults::privacy()]));
    $device = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]));
    $camera = Tenant::withoutScope(fn () => Camera::factory()->create(['edge_device_id' => $device->id, 'venue_id' => $venue->id, 'organization_id' => $org->id]));
    $code = app(DeviceActivation::class)->issueCode($device);
    $token = test()->postJson('/api/edge/v1/activate', ['activation_code' => $code])->assertOk()->json('data.device_token');

    return [$org, $venue, $camera, ['Authorization' => 'Bearer '.$token]];
}

function hallUser(Organization $org, Role $role, ?Venue $venue = null): array
{
    $user = User::factory()->create();
    Membership::factory()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'role' => $role, 'venue_id' => $role === Role::Owner ? null : $venue?->id]);

    return [$user, ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Organization-Id' => (string) $org->id]];
}

function hallTable(Venue $venue, array $attrs = []): Table
{
    return Tenant::withoutScope(fn () => Table::factory()->create(array_replace(['venue_id' => $venue->id, 'organization_id' => $venue->organization_id, 'status' => 'free', 'status_since' => now()->subDay()], $attrs)));
}

function hallAssign(User $user, Venue $venue, ?Table $table = null, ?Zone $zone = null): void
{
    Tenant::withoutScope(function () use ($user, $venue, $table, $zone) {
        $shift = Shift::create(['organization_id' => $venue->organization_id, 'venue_id' => $venue->id, 'user_id' => $user->id, 'started_at' => now()->subHour()]);
        StaffAssignment::create(['organization_id' => $venue->organization_id, 'shift_id' => $shift->id, 'user_id' => $user->id, 'table_id' => $table?->id, 'zone_id' => $zone?->id]);
    });
}

function hallObs(Table $table, Camera $camera, CarbonImmutable $base, float $t, int $g = 0, int $s = 0, ?bool $w = null): array
{
    return [
        'uuid' => (string) Str::uuid(), 'camera_id' => $camera->id, 'table_id' => $table->id,
        'occurred_at' => $base->addMilliseconds((int) round($t * 1000))->format('Y-m-d\TH:i:s.v\Z'),
        'people_count' => $g + $s, 'staff_count' => $s, 'tableware' => $w, 'confidence' => 0.9, 'occluded' => false,
    ];
}

function hallSend($test, array $edge, Table $table, Camera $camera, CarbonImmutable $base, array $times, int $g = 0, int $s = 0, ?bool $w = null): void
{
    $items = array_map(fn ($t) => hallObs($table, $camera, $base, $t, $g, $s, $w), $times);
    $test->postJson('/api/edge/v1/observations', ['items' => $items], $edge)->assertOk()->assertJsonPath('data.accepted', count($items));
}

function hallOpenSessions(Table $table): int
{
    return TableSession::withoutGlobalScopes()->where('table_id', $table->id)->whereNull('closed_at')->count();
}

function hallStatus(Table $table): string
{
    return Table::withoutGlobalScopes()->findOrFail($table->id)->status->value;
}

function hallEvent(Venue $venue, ?Table $table, EventType $type, DateTimeInterface $at, array $attrs = []): TableEvent
{
    return Tenant::withoutScope(fn () => TableEvent::create($attrs + [
        'uuid' => (string) Str::uuid(), 'organization_id' => $venue->organization_id, 'venue_id' => $venue->id, 'table_id' => $table?->id,
        'type' => $type, 'source' => EventSource::Ai, 'occurred_at' => $at, 'payload' => [],
    ]));
}

describe('full table life through the API', function () {
    it('edge observations and manual actions produce the expected sessions and metrics', function () {
        $this->travelTo($base = CarbonImmutable::parse('2026-11-15T14:00:00Z'));
        [$org, $venue, $camera, $edge] = hallWorld();
        $table = hallTable($venue);
        [$waiter, $w] = hallUser($org, Role::Waiter, $venue);
        [, $manager] = hallUser($org, Role::Manager, $venue);
        hallAssign($waiter, $venue, $table);

        // 1. guests sit (confirmed after 20 s)
        $this->travelTo($base->addSeconds(20));
        hallSend($this, $edge, $table, $camera, $base, [0, 10, 20], g: 2);
        expect(hallStatus($table))->toBe('seated')->and(hallOpenSessions($table))->toBe(1);
        $this->getJson("/api/v1/venues/{$venue->id}/hall-state", $manager)
            ->assertOk()->assertJsonPath('data.summary.seated', 1)->assertJsonPath('data.summary.free', 0)->assertJsonPath('data.tables.0.status', 'seated')
            ->assertJsonPath('data.tables.0.timer.type', 'wait');

        // 2. the waiter taps "I'm on it" after 100 s
        $this->travelTo($base->addSeconds(100));
        $this->postJson("/api/v1/tables/{$table->id}/service-started", [], $w)->assertOk()->assertJsonPath('data.status', 'serving')->assertJsonPath('data.timer.type', 'stay');
        $this->travelTo($base->addSeconds(200));
        hallSend($this, $edge, $table, $camera, $base, [30, 60, 90, 100, 110, 120, 130, 140, 150, 160, 170, 180, 190, 200], g: 2);
        expect(hallStatus($table))->toBe('serving')->and(hallOpenSessions($table))->toBe(1);

        // 3. guests leave with dishes still on the table
        $this->travelTo($base->addSeconds(280));
        hallSend($this, $edge, $table, $camera, $base, [210, 220, 230, 240, 250, 260, 270], g: 0, w: true);
        expect(hallStatus($table))->toBe('cleaning')->and(hallOpenSessions($table))->toBe(1);
        $this->getJson("/api/v1/venues/{$venue->id}/hall-state", $manager)->assertJsonPath('data.summary.cleaning', 1)->assertJsonPath('data.tables.0.timer.type', 'cleaning');

        // 4. the waiter confirms the cleaning
        $this->travelTo($base->addSeconds(300));
        $this->postJson("/api/v1/tables/{$table->id}/cleaned", [], $w)->assertOk()->assertJsonPath('data.status', 'free')->assertJsonPath('data.session', null)->assertJsonPath('data.timer', null);
        expect(hallOpenSessions($table))->toBe(0);

        $sessions = $this->getJson("/api/v1/tables/{$table->id}/sessions", $manager)->assertOk()->assertJsonPath('meta.total', 1)->json('data');
        $first = $sessions[0];
        expect($first)->toMatchArray([
            'seated_at' => '2026-11-15T14:00:00.000Z', 'first_service_at' => '2026-11-15T14:01:40.000Z', 'left_at' => '2026-11-15T14:03:30.000Z',
            'cleaning_started_at' => '2026-11-15T14:03:30.000Z', 'cleaned_at' => '2026-11-15T14:05:00.000Z', 'closed_at' => '2026-11-15T14:05:00.000Z',
            'is_open' => false, 'guests_peak' => 2, 'wait_seconds' => 100, 'service_seconds' => 210, 'cleaning_seconds' => 90, 'turnover_seconds' => 90,
            'table_number' => $table->number, 'source' => 'ai', 'elapsed_seconds' => 210,
        ])->and($first['waiter']['id'])->toBe($waiter->id)->and((float) $first['guests_avg'])->toBe(2.0);

        // 5. a second visit; the manager frees the table by hand while it is occupied
        $this->travelTo($base->addSeconds(420));
        hallSend($this, $edge, $table, $camera, $base, [330, 340, 350, 360], g: 3);
        expect(hallStatus($table))->toBe('seated')->and(hallOpenSessions($table))->toBe(1);
        $this->travelTo($base->addSeconds(430));
        $this->patchJson("/api/v1/tables/{$table->id}/status", ['status' => 'free', 'reason' => 'AI error'], $manager)->assertOk()->assertJsonPath('data.status', 'free');
        expect(hallOpenSessions($table))->toBe(0);

        $list = $this->getJson("/api/v1/venues/{$venue->id}/sessions", $manager)->assertOk()->assertJsonPath('meta.total', 2)->json('data');
        expect($list[0]['flags'])->toBe(['manual' => true, 'never_served' => true])->and($list[0]['is_open'])->toBeFalse()->and($list[0]['seated_at'])->toBe('2026-11-15T14:05:30.000Z')
            ->and($list[1]['id'])->toBe($first['id']);

        // the event feed tells the whole story, newest first
        $types = collect($this->getJson("/api/v1/venues/{$venue->id}/events?per_page=100", $manager)->assertOk()->json('data'))->pluck('type')->all();
        expect($types[0])->toBe('table.status_manual')->and(array_count_values($types))->toMatchArray([
            'table.seated' => 2, 'table.service_started' => 1, 'table.guests_left' => 1, 'table.cleaning_started' => 1, 'table.cleaned' => 1, 'table.status_manual' => 1,
        ])->and($types)->toHaveCount(7);

        $this->travelBack();
    });
});

describe('PATCH /tables/{id}/status', function () {
    it('changes the status at once, holds it, audits it and records who did it', function () {
        [$org, $venue] = hallWorld();
        $table = hallTable($venue);
        [$host, $h] = hallUser($org, Role::Host, $venue);

        $this->patchJson("/api/v1/tables/{$table->id}/status", ['status' => 'reserved', 'reason' => 'VIP'], $h)
            ->assertOk()->assertJsonPath('data.status', 'reserved');

        $fresh = Table::withoutGlobalScopes()->find($table->id);
        expect($fresh->status)->toBe(TableStatus::Reserved)->and($fresh->status_locked_until->isFuture())->toBeTrue()
            ->and($fresh->status_locked_until->between(now()->addSeconds(115), now()->addSeconds(125)))->toBeTrue();
        $event = TableEvent::withoutGlobalScopes()->where('table_id', $table->id)->firstOrFail();
        expect($event->type)->toBe(EventType::TableStatusManual)->and($event->source)->toBe(EventSource::Manual)->and($event->user_id)->toBe($host->id)
            ->and($event->from_status)->toBe('free')->and($event->to_status)->toBe('reserved')->and($event->payload)->toBe(['reason' => 'VIP']);
        $audit = AuditLog::withoutGlobalScopes()->where('action', 'table.status_changed')->where('organization_id', $org->id)->firstOrFail();
        expect($audit->before)->toBe(['status' => 'free'])->and($audit->after)->toEqual(['status' => 'reserved', 'reason' => 'VIP'])->and($audit->user_id)->toBe($host->id);
    });

    it('lets the last edit win (no table_locked)', function () {
        [$org, $venue] = hallWorld();
        $table = hallTable($venue);
        [, $h] = hallUser($org, Role::Manager, $venue);

        $this->patchJson("/api/v1/tables/{$table->id}/status", ['status' => 'serving'], $h)->assertOk()->assertJsonPath('data.status', 'serving');
        $this->patchJson("/api/v1/tables/{$table->id}/status", ['status' => 'cleaning'], $h)->assertOk()->assertJsonPath('data.status', 'cleaning');
        $this->patchJson("/api/v1/tables/{$table->id}/status", ['status' => 'free'], $h)->assertOk()->assertJsonPath('data.status', 'free');
        expect(hallOpenSessions($table))->toBe(0);
    });

    it('does not let observations override a manual change during the hold', function () {
        [$org, $venue, $camera, $edge] = hallWorld();
        $table = hallTable($venue);
        [, $h] = hallUser($org, Role::Manager, $venue);
        $this->patchJson("/api/v1/tables/{$table->id}/status", ['status' => 'reserved'], $h)->assertOk();

        $base = CarbonImmutable::now()->subSeconds(5);
        hallSend($this, $edge, $table, $camera, $base, [-30, -20, -10, 0], g: 3);

        expect(hallStatus($table))->toBe('reserved');
    });

    it('validates the status', function (mixed $status) {
        [$org, $venue] = hallWorld();
        $table = hallTable($venue);
        [, $h] = hallUser($org, Role::Manager, $venue);

        $this->patchJson("/api/v1/tables/{$table->id}/status", ['status' => $status], $h)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    })->with(['seated', 'waiting', 'unknown', 'bogus', null, '']);

    it('follows the permission matrix', function (Role $role, string $status, bool $allowed) {
        [$org, $venue] = hallWorld();
        $table = hallTable($venue);
        [, $h] = hallUser($org, $role, $venue);

        $res = $this->patchJson("/api/v1/tables/{$table->id}/status", ['status' => $status], $h);
        $allowed ? $res->assertOk() : $res->assertForbidden();
    })->with([
        'owner' => [Role::Owner, 'free', true], 'manager' => [Role::Manager, 'cleaning', true], 'host' => [Role::Host, 'serving', true],
        'waiter without assignment' => [Role::Waiter, 'serving', false], 'installer' => [Role::Installer, 'free', false],
    ]);

    it('lets a waiter set serving on own tables and free only after cleaning', function () {
        [$org, $venue] = hallWorld();
        $mine = hallTable($venue, ['number' => 'A1']);
        $foreign = hallTable($venue, ['number' => 'B1']);
        [$waiter, $h] = hallUser($org, Role::Waiter, $venue);
        hallAssign($waiter, $venue, $mine);

        $this->patchJson("/api/v1/tables/{$foreign->id}/status", ['status' => 'serving'], $h)->assertForbidden();
        $this->patchJson("/api/v1/tables/{$mine->id}/status", ['status' => 'reserved'], $h)->assertForbidden();
        $this->patchJson("/api/v1/tables/{$mine->id}/status", ['status' => 'free'], $h)->assertForbidden(); // not cleaning
        $this->patchJson("/api/v1/tables/{$mine->id}/status", ['status' => 'serving'], $h)->assertOk();
        Table::withoutGlobalScopes()->whereKey($mine->id)->update(['status' => 'cleaning']);
        $this->patchJson("/api/v1/tables/{$mine->id}/status", ['status' => 'free'], $h)->assertOk()->assertJsonPath('data.status', 'free');
    });

    it('covers a waiter assigned to the whole zone', function () {
        [$org, $venue] = hallWorld();
        $zone = Tenant::withoutScope(fn () => Zone::factory()->create(['venue_id' => $venue->id]));
        $table = hallTable($venue, ['zone_id' => $zone->id]);
        [$waiter, $h] = hallUser($org, Role::Waiter, $venue);
        hallAssign($waiter, $venue, zone: $zone);

        $this->patchJson("/api/v1/tables/{$table->id}/status", ['status' => 'serving'], $h)->assertOk();
    });
});

describe('service-started and cleaned', function () {
    it('service-started moves seated and waiting tables to serving with the user, source app, no hold', function () {
        [$org, $venue, $camera, $edge] = hallWorld();
        $table = hallTable($venue);
        [$waiter, $w] = hallUser($org, Role::Waiter, $venue);
        hallAssign($waiter, $venue, $table);
        hallSend($this, $edge, $table, $camera, CarbonImmutable::now()->subSeconds(30), [0, 10, 20], g: 2);
        expect(hallStatus($table))->toBe('seated');

        $this->postJson("/api/v1/tables/{$table->id}/service-started", [], $w)->assertOk()->assertJsonPath('data.status', 'serving');

        $session = TableSession::withoutGlobalScopes()->where('table_id', $table->id)->firstOrFail();
        $event = TableEvent::withoutGlobalScopes()->where('type', 'table.service_started')->firstOrFail();
        expect($session->waiter_user_id)->toBe($waiter->id)->and($session->first_service_at)->not->toBeNull()
            ->and($event->source)->toBe(EventSource::App)->and($event->user_id)->toBe($waiter->id)
            ->and(Table::withoutGlobalScopes()->find($table->id)->status_locked_until)->toBeNull();
    });

    it('answers 409 when the action does not apply to the status', function (string $status, string $action) {
        [$org, $venue] = hallWorld();
        $table = hallTable($venue, ['status' => $status]);
        [, $h] = hallUser($org, Role::Manager, $venue);

        $this->postJson("/api/v1/tables/{$table->id}/$action", [], $h)->assertStatus(409)->assertJsonPath('error.code', 'conflict');
        expect(hallStatus($table))->toBe($status);
    })->with([['free', 'service-started'], ['serving', 'service-started'], ['cleaning', 'service-started'], ['free', 'cleaned'], ['seated', 'cleaned'], ['serving', 'cleaned']]);

    it('cleaned closes the session of a cleaning table', function () {
        [$org, $venue, $camera, $edge] = hallWorld();
        $table = hallTable($venue);
        [, $h] = hallUser($org, Role::Host, $venue);
        $base = CarbonImmutable::now()->subSeconds(400);
        hallSend($this, $edge, $table, $camera, $base, [0, 10, 20, 30, 40], g: 2);
        hallSend($this, $edge, $table, $camera, $base, [50, 60, 70, 80, 90, 100, 110], g: 0, w: true);
        expect(hallStatus($table))->toBe('cleaning');

        $this->postJson("/api/v1/tables/{$table->id}/cleaned", [], $h)->assertOk()->assertJsonPath('data.status', 'free');

        $s = TableSession::withoutGlobalScopes()->where('table_id', $table->id)->firstOrFail();
        expect($s->closed_at)->not->toBeNull()->and($s->cleaned_at)->not->toBeNull()->and($s->cleaning_seconds)->toBeGreaterThan(200)
            ->and(TableEvent::withoutGlobalScopes()->where('type', 'table.cleaned')->firstOrFail()->source)->toBe(EventSource::App);
    });

    it('applies the permission matrix to waiters', function () {
        [$org, $venue] = hallWorld();
        $table = hallTable($venue, ['status' => 'seated']);
        [$waiter, $h] = hallUser($org, Role::Waiter, $venue);

        $this->postJson("/api/v1/tables/{$table->id}/service-started", [], $h)->assertForbidden(); // not assigned
        hallAssign($waiter, $venue, $table);
        $this->postJson("/api/v1/tables/{$table->id}/cleaned", [], $h)->assertForbidden();        // not cleaning
    });
});

describe('POST /tables/{id}/feedback', function () {
    it('stores "AI was wrong" as a manual event without changing the status', function () {
        [$org, $venue] = hallWorld();
        $table = hallTable($venue, ['status' => 'seated']);
        [$waiter, $h] = hallUser($org, Role::Waiter, $venue);

        $this->postJson("/api/v1/tables/{$table->id}/feedback", ['kind' => 'wrong_status', 'expected_status' => 'free', 'note' => 'nobody here'], $h)->assertNoContent();

        $e = TableEvent::withoutGlobalScopes()->where('table_id', $table->id)->firstOrFail();
        expect($e->type)->toBe(EventType::TableStatusManual)->and($e->source)->toBe(EventSource::Manual)->and($e->user_id)->toBe($waiter->id)
            ->and($e->from_status)->toBe('seated')->and($e->to_status)->toBe('free')
            ->and($e->payload)->toEqual(['feedback' => true, 'kind' => 'wrong_status', 'note' => 'nobody here'])
            ->and(hallStatus($table))->toBe('seated');
    });

    it('validates the body', function (array $body) {
        [$org, $venue] = hallWorld();
        $table = hallTable($venue);
        [, $h] = hallUser($org, Role::Manager, $venue);

        $this->postJson("/api/v1/tables/{$table->id}/feedback", $body, $h)->assertStatus(422);
    })->with([[[]], [['kind' => 'other', 'expected_status' => 'free']], [['kind' => 'wrong_status', 'expected_status' => 'nope']], [['kind' => 'wrong_status', 'expected_status' => 'free', 'note' => str_repeat('x', 501)]]]);
});

describe('GET /venues/{id}/hall-state', function () {
    it('returns active tables, the status summary, device counts and server time', function () {
        [$org, $venue] = hallWorld();
        foreach (['free', 'free', 'seated', 'waiting', 'serving', 'serving', 'cleaning', 'unknown', 'reserved'] as $i => $status) {
            hallTable($venue, ['number' => 'T'.($i + 1), 'status' => $status]);
        }
        hallTable($venue, ['number' => 'X', 'status' => 'free', 'is_active' => false]);
        hallTable($venue, ['number' => 'D', 'status' => 'free'])->delete();
        Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id, 'status' => 'online']));
        Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id, 'status' => 'pending']));
        [, $h] = hallUser($org, Role::Host, $venue);

        $res = $this->getJson("/api/v1/venues/{$venue->id}/hall-state", $h)->assertOk();

        expect($res->json('data.summary'))->toBe(['free' => 2, 'seated' => 1, 'waiting' => 1, 'serving' => 2, 'cleaning' => 1, 'reserved' => 1, 'unknown' => 1])
            ->and($res->json('data.tables'))->toHaveCount(9)
            ->and($res->json('data.devices'))->toBe(['online' => 1, 'offline' => 0]) // pending devices are not counted
            ->and($res->json('data.queue'))->toBeNull()->and($res->json('data.next_free'))->toBeNull()
            ->and($res->json('data.server_time'))->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/');
    });

    it('is visible to every role of the venue and hidden from other organizations', function (Role $role) {
        [$org, $venue] = hallWorld();
        hallTable($venue);
        [, $h] = hallUser($org, $role, $venue);
        [$otherOrg] = hallWorld();
        [, $foreign] = hallUser($otherOrg, Role::Owner);

        $this->getJson("/api/v1/venues/{$venue->id}/hall-state", $h)->assertOk()->assertJsonCount(1, 'data.tables');
        $this->getJson("/api/v1/venues/{$venue->id}/hall-state", $foreign)->assertNotFound();
    })->with([Role::Owner, Role::Manager, Role::Host, Role::Waiter, Role::Installer]);

    it('shows the live timer fields of a waiting table', function () {
        [$org, $venue] = hallWorld();
        $table = hallTable($venue, ['status' => 'seated']);
        $session = Tenant::withoutScope(fn () => TableSession::create(['organization_id' => $org->id, 'venue_id' => $venue->id, 'table_id' => $table->id, 'seated_at' => now()->subSeconds(400)]));
        Table::withoutGlobalScopes()->whereKey($table->id)->update(['status' => 'waiting', 'current_session_id' => $session->id]);
        [, $h] = hallUser($org, Role::Host, $venue);

        $t = $this->getJson("/api/v1/venues/{$venue->id}/hall-state", $h)->assertOk()->json('data.tables.0');

        expect($t['status'])->toBe('waiting')->and($t['timer']['type'])->toBe('wait')->and($t['timer']['threshold_sec'])->toBe(300)
            ->and($t['timer']['elapsed_sec'])->toBeGreaterThanOrEqual(400)->and($t['session']['id'])->toBe($session->id);
    });
});

describe('GET /venues/{id}/events', function () {
    it('filters by type, table, period, source and clip; newest first; paginated', function () {
        [$org, $venue] = hallWorld();
        [$a, $b] = [hallTable($venue, ['number' => 'A']), hallTable($venue, ['number' => 'B'])];
        $t0 = CarbonImmutable::parse('2026-11-15T10:00:00Z');
        $clip = Tenant::withoutScope(fn () => Clip::create(['organization_id' => $org->id, 'venue_id' => $venue->id, 'camera_id' => Camera::factory()->create(['edge_device_id' => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id])->id, 'venue_id' => $venue->id, 'organization_id' => $org->id])->id, 'storage_path' => 'x', 'duration_sec' => 20, 'status' => 'ready', 'expires_at' => now()->addDay()]));
        $e1 = hallEvent($venue, $a, EventType::TableSeated, $t0);
        $e2 = hallEvent($venue, $a, EventType::TableWaitExceeded, $t0->addMinutes(5), ['clip_id' => $clip->id]);
        $e3 = hallEvent($venue, $b, EventType::TableSeated, $t0->addMinutes(6), ['source' => EventSource::Manual]);
        $e4 = hallEvent($venue, $b, EventType::TableCleaned, $t0->addDay());
        [, $h] = hallUser($org, Role::Manager, $venue);
        $ids = fn (string $qs) => collect($this->getJson("/api/v1/venues/{$venue->id}/events$qs", $h)->assertOk()->json('data'))->pluck('id')->all();

        expect($ids(''))->toBe([$e4->id, $e3->id, $e2->id, $e1->id])
            ->and($ids('?type[]=table.seated'))->toBe([$e3->id, $e1->id])
            ->and($ids('?type[]=table.seated&type[]=table.cleaned'))->toBe([$e4->id, $e3->id, $e1->id])
            ->and($ids('?table_id='.$a->id))->toBe([$e2->id, $e1->id])
            ->and($ids('?source=manual'))->toBe([$e3->id])
            ->and($ids('?with_clip=1'))->toBe([$e2->id])
            ->and($ids('?from=2026-11-15T10:03:00Z&to=2026-11-15T10:30:00Z'))->toBe([$e3->id, $e2->id])
            ->and($ids('?from=2026-11-15&to=2026-11-15'))->toBe([$e3->id, $e2->id, $e1->id]);

        $page = $this->getJson("/api/v1/venues/{$venue->id}/events?per_page=2&page=2", $h)->assertOk();
        expect($page->json('meta'))->toBe(['page' => 2, 'per_page' => 2, 'total' => 4, 'last_page' => 2])->and(collect($page->json('data'))->pluck('id')->all())->toBe([$e2->id, $e1->id]);

        $row = $this->getJson("/api/v1/venues/{$venue->id}/events?with_clip=1", $h)->json('data.0');
        expect($row)->toMatchArray(['uuid' => $e2->uuid, 'type' => 'table.wait_exceeded', 'table_id' => $a->id, 'table_number' => 'A', 'source' => 'ai'])
            ->and($row['clip'])->toBe(['id' => $clip->id, 'status' => 'ready'])->and($row['occurred_at'])->toBe('2026-11-15T10:05:00.000Z')->and($row['user'])->toBeNull();
    });

    it('validates the filters', function (string $qs) {
        [$org, $venue] = hallWorld();
        [, $h] = hallUser($org, Role::Manager, $venue);

        $this->getJson("/api/v1/venues/{$venue->id}/events$qs", $h)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    })->with(['?type[]=table.exploded', '?from=garbage', '?source=robot', '?table_id=abc']);

    it('limits a waiter to the tables of the current shift and denies installers', function () {
        [$org, $venue] = hallWorld();
        [$mine, $other] = [hallTable($venue, ['number' => 'M']), hallTable($venue, ['number' => 'O'])];
        hallEvent($venue, $mine, EventType::TableSeated, now());
        hallEvent($venue, $other, EventType::TableSeated, now());
        [$waiter, $w] = hallUser($org, Role::Waiter, $venue);
        [, $host] = hallUser($org, Role::Host, $venue);
        [, $installer] = hallUser($org, Role::Installer, $venue);

        $this->getJson("/api/v1/venues/{$venue->id}/events", $w)->assertOk()->assertJsonCount(0, 'data'); // no shift yet
        hallAssign($waiter, $venue, $mine);
        $rows = $this->getJson("/api/v1/venues/{$venue->id}/events", $w)->assertOk()->assertJsonCount(1, 'data')->json('data');
        expect($rows[0]['table_id'])->toBe($mine->id);
        $this->getJson("/api/v1/venues/{$venue->id}/events", $host)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/api/v1/venues/{$venue->id}/events", $installer)->assertForbidden();
    });
});

describe('sessions', function () {
    it('lists sessions of a table and of a venue with period filters, waiters see own tables only', function () {
        [$org, $venue] = hallWorld();
        [$a, $b] = [hallTable($venue, ['number' => 'A']), hallTable($venue, ['number' => 'B'])];
        $mk = fn (Table $t, string $seated, ?string $closed) => Tenant::withoutScope(fn () => TableSession::create([
            'organization_id' => $org->id, 'venue_id' => $venue->id, 'table_id' => $t->id, 'seated_at' => $seated, 'closed_at' => $closed, 'guests_peak' => 3, 'flags' => [],
        ]));
        $s1 = $mk($a, '2026-11-14 12:00:00', '2026-11-14 13:00:00');
        $s2 = $mk($a, '2026-11-15 12:00:00', null);
        $s3 = $mk($b, '2026-11-15 18:00:00', '2026-11-15 19:00:00');
        [, $h] = hallUser($org, Role::Manager, $venue);
        $ids = fn (string $url) => collect($this->getJson($url, $h)->assertOk()->json('data'))->pluck('id')->all();

        expect($ids("/api/v1/tables/{$a->id}/sessions"))->toBe([$s2->id, $s1->id])
            ->and($ids("/api/v1/venues/{$venue->id}/sessions"))->toBe([$s3->id, $s2->id, $s1->id])
            ->and($ids("/api/v1/venues/{$venue->id}/sessions?from=2026-11-15"))->toBe([$s3->id, $s2->id])
            ->and($ids("/api/v1/venues/{$venue->id}/sessions?from=2026-11-14&to=2026-11-14"))->toBe([$s1->id])
            ->and($ids("/api/v1/venues/{$venue->id}/sessions?table_id={$b->id}"))->toBe([$s3->id]);

        $open = collect($this->getJson("/api/v1/tables/{$a->id}/sessions", $h)->json('data'))->firstWhere('id', $s2->id);
        expect($open['is_open'])->toBeTrue()->and($open['closed_at'])->toBeNull()->and($open['elapsed_seconds'])->toBeGreaterThan(0);

        [$waiter, $w] = hallUser($org, Role::Waiter, $venue);
        hallAssign($waiter, $venue, $b);
        expect(collect($this->getJson("/api/v1/venues/{$venue->id}/sessions", $w)->assertOk()->json('data'))->pluck('id')->all())->toBe([$s3->id]);
        $this->getJson("/api/v1/tables/{$a->id}/sessions", $w)->assertOk()->assertJsonCount(0, 'data');
    });
});
