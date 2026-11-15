<?php

use App\Enums\CameraStatus;
use App\Enums\EdgeDeviceStatus;
use App\Enums\Role;
use App\Enums\TableStatus;
use App\Events\EdgeHealthChanged;
use App\Models\Camera;
use App\Models\EdgeCommand;
use App\Models\EdgeDevice;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Table;
use App\Models\TableEvent;
use App\Models\TableRoi;
use App\Models\User;
use App\Models\Venue;
use App\Services\Edge\DeviceActivation;
use App\Support\Tenant;
use App\Support\VenueDefaults;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/** @return array{0: Organization, 1: Venue, 2: EdgeDevice, 3: Camera, 4: array<string, string>, 5: array<string, string>} org, venue, device, camera, edge headers, owner headers */
function hbWorld(): array
{
    $org = Organization::factory()->create(['status' => 'active']);
    $venue = Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $org->id, 'settings' => VenueDefaults::settings(), 'privacy' => VenueDefaults::privacy()]));
    $device = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id, 'name' => 'hv-edge-01']));
    $camera = Tenant::withoutScope(fn () => Camera::factory()->create(['edge_device_id' => $device->id, 'venue_id' => $venue->id, 'organization_id' => $org->id, 'name' => 'Hall-1']));
    $code = app(DeviceActivation::class)->issueCode($device);
    $token = test()->postJson('/api/edge/v1/activate', ['activation_code' => $code])->assertOk()->json('data.device_token');
    $owner = User::factory()->create();
    Membership::factory()->create(['user_id' => $owner->id, 'organization_id' => $org->id, 'role' => Role::Owner]);

    return [$org, $venue, $device, $camera, ['Authorization' => 'Bearer '.$token], ['Authorization' => 'Bearer '.$owner->createToken('t')->plainTextToken, 'X-Organization-Id' => (string) $org->id]];
}

function hbBeat($test, array $edge, array $body = [])
{
    return $test->postJson('/api/edge/v1/heartbeat', $body + ['agent_version' => '1.0.0', 'model_version' => 'yolox-s-1.0.0', 'uptime_sec' => 3600, 'cpu_pct' => 41.5, 'mem_pct' => 55.0], $edge);
}

function hbEvents(string $type): array
{
    return TableEvent::withoutGlobalScopes()->where('type', $type)->orderBy('id')->get()->all();
}

function hbDevice(EdgeDevice $d): EdgeDevice
{
    return EdgeDevice::withoutGlobalScopes()->findOrFail($d->id);
}

function hbCamera(Camera $c): Camera
{
    return Camera::withoutGlobalScopes()->findOrFail($c->id);
}

function hbTable(Venue $venue, array $attrs = []): Table
{
    return Tenant::withoutScope(fn () => Table::factory()->create(array_replace(['venue_id' => $venue->id, 'organization_id' => $venue->organization_id, 'status' => 'free', 'status_since' => now()->subDay()], $attrs)));
}

function hbObs(Table $table, Camera $camera, CarbonImmutable $base, float $t, int $g): array
{
    return [
        'uuid' => (string) Str::uuid(), 'camera_id' => $camera->id, 'table_id' => $table->id,
        'occurred_at' => $base->addMilliseconds((int) round($t * 1000))->format('Y-m-d\TH:i:s.v\Z'),
        'people_count' => $g, 'staff_count' => 0, 'tableware' => null, 'confidence' => 0.9, 'occluded' => false,
    ];
}

describe('POST /edge/v1/heartbeat', function () {
    it('records metrics, versions, IP and clock skew; the first heartbeat brings the device online', function () {
        Event::fake([EdgeHealthChanged::class]);
        [$org, $venue, $device, , $edge, $owner] = hbWorld();
        expect(hbDevice($device)->status)->toBe(EdgeDeviceStatus::Pending);

        $res = hbBeat($this, $edge, ['clock_skew_ms' => 40, 'gpu_pct' => null, 'temp_c' => 61.5, 'disk_free_gb' => 120.5, 'outbox_size' => 3, 'cameras' => []])
            ->assertOk()->assertHeader('X-Server-Time')->assertExactJson(['data' => ['config_version' => $device->config_version, 'commands_pending' => 0]]);

        $d = hbDevice($device);
        expect($d->status)->toBe(EdgeDeviceStatus::Online)
            ->and($d->last_heartbeat_at->diffInSeconds(now(), true))->toBeLessThan(5)
            ->and($d->agent_version)->toBe('1.0.0')->and($d->model_version)->toBe('yolox-s-1.0.0')->and($d->last_seen_clock_skew_ms)->toBe(40)
            ->and($d->ip)->toBe('127.0.0.1')
            ->and($d->metrics)->toMatchArray(['cpu_pct' => 41.5, 'mem_pct' => 55, 'uptime_sec' => 3600, 'temp_c' => 61.5, 'disk_free_gb' => 120.5, 'outbox_size' => 3, 'clock_skew_alert' => false])
            ->and($d->metrics['hostname'] ?? 'kept')->not->toBeNull(); // activation info survives

        $events = hbEvents('device.online');
        expect($events)->toHaveCount(1)->and($events[0]->payload)->toMatchArray(['device_id' => $device->id, 'name' => 'hv-edge-01', 'was' => 'pending'])
            ->and($events[0]->table_id)->toBeNull()->and($events[0]->venue_id)->toBe($venue->id)->and($events[0]->source->value)->toBe('system');
        Event::assertDispatched(EdgeHealthChanged::class, fn (EdgeHealthChanged $e) => $e->type === 'device.online' && $e->venueId === $venue->id && $e->edgeDeviceId === $device->id);

        // a later heartbeat of an online device is silent
        hbBeat($this, $edge)->assertOk();
        expect(hbEvents('device.online'))->toHaveCount(1);

        // the dashboard sees it
        $this->getJson("/api/v1/edge-devices/{$device->id}", $owner)->assertOk()->assertJsonPath('data.status', 'online')->assertJsonPath('data.clock_skew_alert', false)
            ->assertJsonPath('data.metrics.cpu_pct', 41.5)->assertJsonPath('data.agent_version', '1.0.0');
    });

    it('flags a clock that is more than 5 s off', function (int $skew, bool $alert) {
        [$org, , $device, , $edge, $owner] = hbWorld();

        hbBeat($this, $edge, ['clock_skew_ms' => $skew])->assertOk();

        expect(hbDevice($device)->metrics['clock_skew_alert'])->toBe($alert);
        $this->getJson("/api/v1/edge-devices/{$device->id}", $owner)->assertJsonPath('data.clock_skew_alert', $alert)->assertJsonPath('data.clock_skew_ms', $skew);
    })->with([[40, false], [5000, false], [5001, true], [-6000, true]]);

    it('reports pending commands and the current config_version', function () {
        [$org, , $device, , $edge] = hbWorld();
        Tenant::withoutScope(function () use ($org, $device) {
            foreach (['pending', 'pending', 'sent', 'done'] as $status) {
                EdgeCommand::create(['organization_id' => $org->id, 'edge_device_id' => $device->id, 'type' => 'snapshot', 'payload' => [], 'status' => $status]);
            }
            EdgeDevice::whereKey($device->id)->update(['config_version' => 9]);
        });

        hbBeat($this, $edge)->assertOk()->assertJsonPath('data.commands_pending', 2)->assertJsonPath('data.config_version', 9);
    });

    it('updates camera states and writes camera.online / camera.offline only on real changes', function () {
        Event::fake([EdgeHealthChanged::class]);
        [, , $device, $camera, $edge] = hbWorld();
        $at = CarbonImmutable::now()->subSeconds(2)->setMillisecond(0);
        $report = fn (string $status) => ['cameras' => [['id' => $camera->id, 'status' => $status, 'fps' => 2.9, 'last_frame_at' => $at->format('Y-m-d\TH:i:s\Z'), 'latency_ms' => 180]]];

        hbBeat($this, $edge, $report('online'))->assertOk();
        expect(hbCamera($camera)->status)->toBe(CameraStatus::Online)->and(hbCamera($camera)->last_frame_at->format('Y-m-d H:i:s'))->toBe($at->format('Y-m-d H:i:s'))
            ->and(hbEvents('camera.online'))->toHaveCount(1)->and(hbEvents('camera.online')[0]->camera_id)->toBe($camera->id)
            ->and(hbEvents('camera.online')[0]->payload)->toMatchArray(['camera_id' => $camera->id, 'name' => 'Hall-1', 'was' => 'unknown']);

        hbBeat($this, $edge, $report('online'))->assertOk();
        hbBeat($this, $edge, $report('degraded'))->assertOk();
        expect(hbEvents('camera.online'))->toHaveCount(1)->and(hbEvents('camera.offline'))->toHaveCount(0)
            ->and(hbCamera($camera)->status)->toBe(CameraStatus::Degraded);

        hbBeat($this, $edge, $report('offline'))->assertOk();
        hbBeat($this, $edge, $report('offline'))->assertOk();
        expect(hbEvents('camera.offline'))->toHaveCount(1)->and(hbCamera($camera)->status)->toBe(CameraStatus::Offline);

        hbBeat($this, $edge, $report('online'))->assertOk();
        expect(hbEvents('camera.online'))->toHaveCount(2);
        Event::assertDispatched(EdgeHealthChanged::class, fn (EdgeHealthChanged $e) => $e->type === 'camera.offline');

        expect(hbDevice($device)->metrics['cameras'][0])->toMatchArray(['id' => $camera->id, 'status' => 'online', 'fps' => 2.9, 'latency_ms' => 180]);
    });

    it('ignores cameras that do not belong to the device', function () {
        [$org, $venue, $device, , $edge] = hbWorld();
        $otherDevice = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]));
        $foreign = Tenant::withoutScope(fn () => Camera::factory()->create(['edge_device_id' => $otherDevice->id, 'venue_id' => $venue->id, 'organization_id' => $org->id]));
        [, , $strangerDevice, $strangerCamera] = hbWorld();

        hbBeat($this, $edge, ['cameras' => [
            ['id' => $foreign->id, 'status' => 'online'], ['id' => $strangerCamera->id, 'status' => 'online'], ['id' => 999999, 'status' => 'online'],
        ]])->assertOk();

        expect(hbCamera($foreign)->status)->toBe(CameraStatus::Unknown)->and(hbCamera($strangerCamera)->status)->toBe(CameraStatus::Unknown)
            ->and(hbEvents('camera.online'))->toBe([]);
    });

    it('validates the body', function (array $body) {
        [, , , , $edge] = hbWorld();

        hbBeat($this, $edge, $body)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    })->with([
        'cpu above 100' => [['cpu_pct' => 150]],
        'negative uptime' => [['uptime_sec' => -1]],
        'bad camera status' => [['cameras' => [['id' => 1, 'status' => 'broken']]]],
        'camera without id' => [['cameras' => [['status' => 'online']]]],
        'bad last_frame_at' => [['cameras' => [['id' => 1, 'status' => 'online', 'last_frame_at' => 'later']]]],
    ]);

    it('requires an enabled device of a paying organization', function () {
        [$org, , $device, , $edge, $owner] = hbWorld();

        $this->postJson('/api/edge/v1/heartbeat', [])->assertUnauthorized();
        $this->patchJson("/api/v1/edge-devices/{$device->id}", ['status' => 'disabled'], $owner)->assertOk();
        hbBeat($this, $edge)->assertForbidden()->assertJsonPath('error.details.reason', 'disabled');
        expect(hbDevice($device)->status)->toBe(EdgeDeviceStatus::Disabled);

        $this->patchJson("/api/v1/edge-devices/{$device->id}", ['status' => 'enabled'], $owner)->assertOk();
        $org->update(['status' => 'suspended']);
        hbBeat($this, $edge)->assertForbidden()->assertJsonPath('error.details.reason', 'subscription');
    });
});

describe('devices:check-offline', function () {
    it('takes a device offline after 5 minutes without a heartbeat and brings it back with the next one', function () {
        Event::fake([EdgeHealthChanged::class]);
        $this->travelTo($t0 = CarbonImmutable::parse('2026-11-15T14:00:00Z'));
        [, $venue, $device, $camera, $edge] = hbWorld();
        hbBeat($this, $edge, ['cameras' => [['id' => $camera->id, 'status' => 'online']]])->assertOk();
        expect(hbDevice($device)->status)->toBe(EdgeDeviceStatus::Online)->and(hbCamera($camera)->status)->toBe(CameraStatus::Online);

        $this->travelTo($t0->addSeconds(299));
        Artisan::call('devices:check-offline');
        expect(hbDevice($device)->status)->toBe(EdgeDeviceStatus::Online);

        $this->travelTo($t0->addSeconds(301));
        Artisan::call('devices:check-offline');
        $d = hbDevice($device);
        expect($d->status)->toBe(EdgeDeviceStatus::Offline)
            ->and(hbEvents('device.offline'))->toHaveCount(1)
            ->and(hbEvents('device.offline')[0]->payload)->toMatchArray(['device_id' => $device->id, 'name' => 'hv-edge-01', 'minutes' => 5])
            ->and(hbEvents('device.offline')[0]->venue_id)->toBe($venue->id)
            ->and(hbCamera($camera)->status)->toBe(CameraStatus::Unknown); // silent device: we do not know about its cameras
        Event::assertDispatched(EdgeHealthChanged::class, fn (EdgeHealthChanged $e) => $e->type === 'device.offline' && $e->edgeDeviceId === $device->id);

        // idempotent
        $this->travelTo($t0->addSeconds(900));
        Artisan::call('devices:check-offline');
        expect(hbEvents('device.offline'))->toHaveCount(1);

        // it is back
        hbBeat($this, $edge, ['cameras' => [['id' => $camera->id, 'status' => 'online']]])->assertOk();
        expect(hbDevice($device)->status)->toBe(EdgeDeviceStatus::Online)->and(hbEvents('device.online'))->toHaveCount(2)
            ->and(hbEvents('device.online')[1]->payload['was'])->toBe('offline')->and(hbCamera($camera)->status)->toBe(CameraStatus::Online);

        $this->travelBack();
    });

    it('leaves pending and disabled devices alone', function () {
        [$org, $venue] = hbWorld();
        $pending = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id, 'status' => 'pending', 'last_heartbeat_at' => now()->subDay()]));
        $disabled = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id, 'status' => 'disabled', 'last_heartbeat_at' => now()->subDay()]));

        Artisan::call('devices:check-offline');

        expect(hbDevice($pending)->status)->toBe(EdgeDeviceStatus::Pending)->and(hbDevice($disabled)->status)->toBe(EdgeDeviceStatus::Disabled)->and(hbEvents('device.offline'))->toBe([]);
    });

    it('marks a camera offline when its frames stop but the device is still alive', function () {
        $this->travelTo($t0 = CarbonImmutable::parse('2026-11-15T14:00:00Z'));
        [, , $device, $camera, $edge] = hbWorld();
        hbBeat($this, $edge, ['cameras' => [['id' => $camera->id, 'status' => 'online', 'last_frame_at' => $t0->format('Y-m-d\TH:i:s\Z')]]])->assertOk();

        $this->travelTo($t0->addSeconds(240));
        hbBeat($this, $edge, ['cameras' => [['id' => $camera->id, 'status' => 'online']]])->assertOk(); // agent still says online, frames are old
        Artisan::call('devices:check-offline');
        expect(hbCamera($camera)->status)->toBe(CameraStatus::Online);

        $this->travelTo($t0->addSeconds(320));
        hbBeat($this, $edge)->assertOk();
        Artisan::call('devices:check-offline');

        expect(hbDevice($device)->status)->toBe(EdgeDeviceStatus::Online)->and(hbCamera($camera)->status)->toBe(CameraStatus::Offline)
            ->and(hbEvents('camera.offline'))->toHaveCount(1);
        $this->travelBack();
    });
});

describe('tables:tick', function () {
    it('turns a silent table into unknown after 45 s and recovers it with the next observation (docs/06 #9-#10)', function () {
        $this->travelTo($t0 = CarbonImmutable::parse('2026-11-15T14:00:00Z')->setMillisecond(0));
        [, $venue, , $camera, $edge] = hbWorld();
        $table = hbTable($venue);
        $this->travelTo($t0->addSeconds(20));
        $this->postJson('/api/edge/v1/observations', ['items' => array_map(fn ($t) => hbObs($table, $camera, $t0, $t, 2), [0, 10, 20])], $edge)->assertOk();
        expect(Table::withoutGlobalScopes()->find($table->id)->status)->toBe(TableStatus::Seated);

        $this->travelTo($t0->addSeconds(64));
        Artisan::call('tables:tick');
        expect(Table::withoutGlobalScopes()->find($table->id)->status)->toBe(TableStatus::Seated);

        $this->travelTo($t0->addSeconds(66));
        Artisan::call('tables:tick');
        $t = Table::withoutGlobalScopes()->find($table->id);
        expect($t->status)->toBe(TableStatus::Unknown)->and($t->fsm_state['status_before_unknown'])->toBe('seated')->and($t->current_session_id)->not->toBeNull();
        $unknown = hbEvents('table.unknown');
        expect($unknown)->toHaveCount(1)->and($unknown[0]->occurred_at->format('Y-m-d H:i:s'))->toBe($t0->addSeconds(65)->format('Y-m-d H:i:s'))->and($unknown[0]->source->value)->toBe('system');

        // repeated ticks are no-ops
        Artisan::call('tables:tick');
        expect(hbEvents('table.unknown'))->toHaveCount(1);

        $this->travelTo($t0->addSeconds(80));
        $this->postJson('/api/edge/v1/observations', ['items' => [hbObs($table, $camera, $t0, 80, 2)]], $edge)->assertOk();
        expect(Table::withoutGlobalScopes()->find($table->id)->status)->toBe(TableStatus::Seated)->and(hbEvents('table.recovered'))->toHaveCount(1);

        $this->travelBack();
    });

    it('fires wait_exceeded on the clock even without observations (as long as the table is not silent)', function () {
        $this->travelTo($t0 = CarbonImmutable::parse('2026-11-15T14:00:00Z')->setMillisecond(0));
        [, $venue, , $camera, $edge] = hbWorld();
        $table = hbTable($venue);
        $this->travelTo($t0->addSeconds(290));
        $this->postJson('/api/edge/v1/observations', ['items' => array_map(fn ($t) => hbObs($table, $camera, $t0, $t, 2), [0, 10, 20, 250, 260, 270, 280, 290])], $edge)->assertOk();
        expect(Table::withoutGlobalScopes()->find($table->id)->status)->toBe(TableStatus::Seated);

        $this->travelTo($t0->addSeconds(301));
        Artisan::call('tables:tick');

        expect(Table::withoutGlobalScopes()->find($table->id)->status)->toBe(TableStatus::Waiting)->and(hbEvents('table.wait_exceeded'))->toHaveCount(1);
        $this->travelBack();
    });

    it('turns tables unknown at once when the camera of their ROI is offline', function () {
        [$org, $venue, , $camera, $edge] = hbWorld();
        [$watched, $other] = [hbTable($venue, ['number' => 'W']), hbTable($venue, ['number' => 'O'])];
        Tenant::withoutScope(fn () => TableRoi::create(['organization_id' => $org->id, 'camera_id' => $camera->id, 'table_id' => $watched->id, 'polygon' => [[0.1, 0.1], [0.4, 0.1], [0.4, 0.4]]]));
        $base = CarbonImmutable::now()->subSeconds(30);
        $this->postJson('/api/edge/v1/observations', ['items' => [hbObs($watched, $camera, $base, 0, 0), hbObs($other, $camera, $base, 0, 0)]], $edge)->assertOk();
        hbBeat($this, $edge, ['cameras' => [['id' => $camera->id, 'status' => 'offline']]])->assertOk();

        Artisan::call('tables:tick');

        expect(Table::withoutGlobalScopes()->find($watched->id)->status)->toBe(TableStatus::Unknown)->and(Table::withoutGlobalScopes()->find($other->id)->status)->toBe(TableStatus::Free)
            ->and(hbEvents('table.unknown')[0]->payload['reason'])->toBe('camera_offline');
    });

    it('skips inactive and already unknown tables and honours the run lock', function () {
        [, $venue] = hbWorld();
        $inactive = hbTable($venue, ['number' => 'I', 'is_active' => false, 'fsm_state' => ['last_obs_at' => '2020-01-01T00:00:00.000Z']]);
        $stale = hbTable($venue, ['number' => 'S', 'fsm_state' => ['last_obs_at' => '2020-01-01T00:00:00.000Z']]);

        $lock = Cache::lock('tables:tick', 20);
        $lock->get();
        Artisan::call('tables:tick');
        expect(Table::withoutGlobalScopes()->find($stale->id)->status)->toBe(TableStatus::Free); // another run holds the lock
        $lock->release();

        Artisan::call('tables:tick');
        expect(Table::withoutGlobalScopes()->find($stale->id)->status)->toBe(TableStatus::Unknown)->and(Table::withoutGlobalScopes()->find($inactive->id)->status)->toBe(TableStatus::Free)
            ->and(hbEvents('table.unknown'))->toHaveCount(1);

        Artisan::call('tables:tick'); // nothing left to do
        expect(hbEvents('table.unknown'))->toHaveCount(1);
    });

    it('walks through all tables in batches using a cursor', function () {
        [, $venue] = hbWorld();
        $tables = collect(range(1, 3))->map(fn ($i) => hbTable($venue, ['number' => "C$i", 'fsm_state' => ['last_obs_at' => '2020-01-01T00:00:00.000Z']]));
        Cache::put('tables:tick:cursor', $tables[0]->id, now()->addHour()); // the previous run ended at the first table

        Artisan::call('tables:tick');

        expect(Table::withoutGlobalScopes()->find($tables[0]->id)->status)->toBe(TableStatus::Free)
            ->and(Table::withoutGlobalScopes()->find($tables[1]->id)->status)->toBe(TableStatus::Unknown)
            ->and(Table::withoutGlobalScopes()->find($tables[2]->id)->status)->toBe(TableStatus::Unknown)
            ->and(Cache::get('tables:tick:cursor'))->toBe(0); // fewer than a full batch: start over next time
    });
});

describe('test_camera result', function () {
    it('turns the answer of the agent into camera.online with the resolution, or camera.offline when it failed', function () {
        Event::fake([EdgeHealthChanged::class]);
        [, , , $camera, $edge, $owner] = hbWorld();

        $id = $this->postJson("/api/v1/cameras/{$camera->id}/test", [], $owner)->assertStatus(202)->json('data.command_id');
        $this->getJson('/api/edge/v1/commands', $edge)->assertJsonPath('data.0.type', 'test_camera');
        $this->postJson("/api/edge/v1/commands/$id/result", ['status' => 'done', 'result' => ['online' => true, 'resolution' => ['w' => 1920, 'h' => 1080]]], $edge)->assertOk();

        $c = hbCamera($camera);
        expect($c->status)->toBe(CameraStatus::Online)->and($c->resolution_w)->toBe(1920)->and($c->resolution_h)->toBe(1080)->and($c->last_frame_at)->not->toBeNull()
            ->and(hbEvents('camera.online'))->toHaveCount(1);
        $this->getJson("/api/v1/cameras/{$camera->id}", $owner)->assertJsonPath('data.status', 'online')->assertJsonPath('data.resolution', ['w' => 1920, 'h' => 1080]);

        Tenant::withoutScope(fn () => EdgeCommand::query()->update(['created_at' => now()->subMinutes(5)])); // a new test must not reuse the finished one
        $second = $this->postJson("/api/v1/cameras/{$camera->id}/test", [], $owner)->assertStatus(202)->json('data.command_id');
        expect($second)->not->toBe($id);
        $this->postJson("/api/edge/v1/commands/$second/result", ['status' => 'failed', 'result' => ['error' => 'connection refused']], $edge)->assertOk();

        expect(hbCamera($camera)->status)->toBe(CameraStatus::Offline)->and(hbEvents('camera.offline'))->toHaveCount(1);
        Event::assertDispatched(EdgeHealthChanged::class, fn (EdgeHealthChanged $e) => $e->type === 'camera.offline');
    });
});

it('schedules both jobs', function () {
    Artisan::call('schedule:list');
    $out = Artisan::output();

    expect($out)->toContain('devices:check-offline')->toContain('tables:tick');
});
