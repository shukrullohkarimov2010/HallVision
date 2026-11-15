<?php

use App\Enums\Role;
use App\Models\Camera;
use App\Models\CameraArea;
use App\Models\EdgeCommand;
use App\Models\EdgeDevice;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Table;
use App\Models\TableRoi;
use App\Models\User;
use App\Models\Venue;
use App\Services\Edge\DeviceActivation;
use App\Support\Tenant;
use App\Support\VenueDefaults;
use Database\Seeders\PlanSeeder;
use Tests\Support\JsonSchema;

/** @return array{0: Organization, 1: Venue, 2: EdgeDevice, 3: array<string, string>, 4: array<string, string>} org, venue, device, edge headers, owner headers */
function cfgWorld(): array
{
    $org = Organization::factory()->create(['status' => 'active']);
    $venue = Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $org->id, 'timezone' => 'Asia/Almaty', 'settings' => VenueDefaults::settings(), 'privacy' => VenueDefaults::privacy()]));
    $device = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]));
    $owner = User::factory()->create();
    Membership::factory()->create(['user_id' => $owner->id, 'organization_id' => $org->id, 'role' => Role::Owner]);

    return [$org, $venue, $device, cfgEdge($device), ['Authorization' => 'Bearer '.$owner->createToken('t')->plainTextToken, 'X-Organization-Id' => (string) $org->id]];
}

function cfgEdge(EdgeDevice $device): array
{
    $code = app(DeviceActivation::class)->issueCode($device);
    $token = test()->postJson('/api/edge/v1/activate', ['activation_code' => $code])->assertOk()->json('data.device_token');

    return ['Authorization' => 'Bearer '.$token];
}

function cfgCamera(Venue $venue, EdgeDevice $device, array $attrs = []): Camera
{
    return Tenant::withoutScope(fn () => Camera::factory()->create(['edge_device_id' => $device->id, 'venue_id' => $venue->id, 'organization_id' => $venue->organization_id] + $attrs));
}

function cfgTable(Venue $venue, array $attrs = []): Table
{
    return Tenant::withoutScope(fn () => Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $venue->organization_id] + $attrs));
}

function cfgSchema(): array
{
    return json_decode((string) file_get_contents(base_path('../docs/contracts/edge-config.schema.json')), true, 512, JSON_THROW_ON_ERROR);
}

const CFG_POLY = [[0.1, 0.4], [0.3, 0.4], [0.3, 0.7], [0.1, 0.7]];

describe('GET /edge/v1/config', function () {
    it('matches the JSON schema contract for a fully configured device', function () {
        $this->seed(PlanSeeder::class);
        [$org, $venue, $device, $edge] = cfgWorld();
        $org->update(['plan_id' => Plan::where('code', 'pro')->value('id')]);
        $table = cfgTable($venue);
        $rtsp = cfgCamera($venue, $device, ['name' => 'Hall-1', 'rtsp_url_encrypted' => 'rtsp://admin:pw@10.0.0.5:554/s1', 'fps_target' => 3]);
        $file = cfgCamera($venue, $device, ['name' => 'Demo', 'source_type' => 'file', 'rtsp_url_encrypted' => null, 'file_path' => '/data/demo.mp4']);
        Tenant::withoutScope(function () use ($org, $rtsp, $table) {
            TableRoi::create(['organization_id' => $org->id, 'camera_id' => $rtsp->id, 'table_id' => $table->id, 'polygon' => CFG_POLY]);
            CameraArea::create(['organization_id' => $org->id, 'camera_id' => $rtsp->id, 'type' => 'entrance_line', 'name' => 'Door', 'geometry' => ['p1' => [0.1, 0.9], 'p2' => [0.4, 0.9], 'in_side' => 'left']]);
            CameraArea::create(['organization_id' => $org->id, 'camera_id' => $rtsp->id, 'type' => 'queue_area', 'name' => 'Queue', 'geometry' => ['polygon' => CFG_POLY]]);
        });

        $res = $this->getJson('/api/edge/v1/config', $edge)->assertOk();
        $body = json_decode($res->getContent(), true);

        expect(JsonSchema::errors($body, cfgSchema()))->toBe([]);

        $d = $body['data'];
        expect($d['config_version'])->toBe($device->config_version)
            ->and($d['venue'])->toBe(['id' => $venue->id, 'timezone' => 'Asia/Almaty'])
            ->and($d['settings']['use_tableware'])->toBeTrue()
            ->and($d['settings']['staff_detection']['mode'])->toBe('both')
            ->and($d['settings']['smoothing_sec'])->toBe(3)
            ->and($d['settings']['clip'])->toBe(['enabled' => true, 'pre_sec' => 10, 'post_sec' => 10, 'blur_faces' => true])
            ->and($d['model']['detector']['name'])->toBe('yolox-s')
            ->and($d['model']['detector']['input'])->toBe([640, 640])
            ->and($d['cameras'])->toHaveCount(2)
            ->and($d['cameras'][0]['url'])->toBe('rtsp://admin:pw@10.0.0.5:554/s1')
            ->and($d['cameras'][0]['file_path'])->toBeNull()
            ->and($d['cameras'][0]['rois'])->toBe([['table_id' => $table->id, 'polygon' => CFG_POLY]])
            ->and($d['cameras'][0]['areas'][0]['geometry'])->toBe(['p1' => [0.1, 0.9], 'p2' => [0.4, 0.9], 'in_side' => 'left'])
            ->and($d['cameras'][0]['areas'][1]['type'])->toBe('queue_area')
            ->and($d['cameras'][1]['url'])->toBeNull()
            ->and($d['cameras'][1]['file_path'])->toBe('/data/demo.mp4');
    });

    it('is valid for a device without cameras and the schema rejects broken documents', function () {
        [, , , $edge] = cfgWorld();

        $body = json_decode($this->getJson('/api/edge/v1/config', $edge)->assertOk()->getContent(), true);
        expect(JsonSchema::errors($body, cfgSchema()))->toBe([])->and($body['data']['cameras'])->toBe([]);

        // The checker itself must catch contract violations (otherwise the test above proves nothing).
        $broken = $body;
        unset($broken['data']['venue']['timezone']);
        $broken['data']['settings']['staff_detection']['mode'] = 'magic';
        $broken['data']['extra'] = 1;
        $broken['data']['cameras'] = [['id' => 1]];
        expect(JsonSchema::errors($broken, cfgSchema()))->not->toBe([])->and(count(JsonSchema::errors($broken, cfgSchema())))->toBeGreaterThanOrEqual(4);
    });

    it('sends ETag = config_version and answers 304 to a matching If-None-Match', function (string $header) {
        [, , $device, $edge] = cfgWorld();
        $version = $device->config_version;

        $first = $this->getJson('/api/edge/v1/config', $edge)->assertOk()->assertHeader('ETag', '"'.$version.'"');
        expect($first->headers->get('Cache-Control'))->toContain('no-store');

        $res = $this->getJson('/api/edge/v1/config', $edge + ['If-None-Match' => str_replace('{v}', (string) $version, $header)]);
        $res->assertStatus(304)->assertHeader('ETag', '"'.$version.'"')->assertHeader('X-Server-Time');
        expect($res->getContent())->toBe('');
    })->with(['"{v}"', 'W/"{v}"', '{v}', '"0", "{v}"', '*']);

    it('answers 200 to a stale If-None-Match and when the version moves on', function () {
        [, $venue, $device, $edge, $owner] = cfgWorld();
        $v = $device->config_version;

        $this->getJson('/api/edge/v1/config', $edge + ['If-None-Match' => '"'.($v + 5).'"'])->assertOk();
        $this->getJson('/api/edge/v1/config', $edge + ['If-None-Match' => '"'.$v.'"'])->assertStatus(304);

        // A camera added through the dashboard bumps the version, so the agent's next poll gets a new document.
        $this->postJson("/api/v1/venues/{$venue->id}/cameras", ['name' => 'New', 'edge_device_id' => $device->id, 'rtsp_url' => 'rtsp://10.0.0.9/s'], $owner)->assertCreated();
        $res = $this->getJson('/api/edge/v1/config', $edge + ['If-None-Match' => '"'.$v.'"'])->assertOk()->assertHeader('ETag', '"'.($v + 1).'"');
        expect($res->json('data.config_version'))->toBe($v + 1)->and($res->json('data.cameras'))->toHaveCount(1);
    });

    it('reflects venue settings and privacy changes made through the API', function () {
        [, $venue, $device, $edge, $owner] = cfgWorld();
        $v = $device->config_version;

        $this->patchJson("/api/v1/venues/{$venue->id}/settings", ['staff_detection' => ['mode' => 'uniform', 'min_ratio' => 0.4], 'use_tableware' => false], $owner)->assertOk();
        $this->patchJson("/api/v1/venues/{$venue->id}/privacy", ['blur_faces' => false, 'confirm_responsibility' => true], $owner)->assertOk();

        $d = $this->getJson('/api/edge/v1/config', $edge)->assertOk()->json('data');
        expect($d['config_version'])->toBeGreaterThan($v)
            ->and($d['settings']['use_tableware'])->toBeFalse()
            ->and($d['settings']['staff_detection']['mode'])->toBe('uniform')
            ->and($d['settings']['staff_detection']['min_ratio'])->toBe(0.4)
            ->and($d['settings']['clip']['blur_faces'])->toBeFalse();
    });

    it('turns clips off when privacy disables them or the plan does not include them', function () {
        $this->seed(PlanSeeder::class);
        [$org, $venue, , $edge, $owner] = cfgWorld();
        $org->update(['plan_id' => Plan::where('code', 'pro')->value('id')]);
        expect($this->getJson('/api/edge/v1/config', $edge)->json('data.settings.clip.enabled'))->toBeTrue();

        $this->patchJson("/api/v1/venues/{$venue->id}/privacy", ['clips_enabled' => false], $owner)->assertOk();
        expect($this->getJson('/api/edge/v1/config', $edge)->json('data.settings.clip.enabled'))->toBeFalse();

        $this->patchJson("/api/v1/venues/{$venue->id}/privacy", ['clips_enabled' => true], $owner)->assertOk();
        $org->update(['plan_id' => Plan::factory()->create(['limits' => ['clips' => false] + Plan::where('code', 'pro')->first()->limits])->id]);
        expect($this->getJson('/api/edge/v1/config', $edge)->json('data.settings.clip.enabled'))->toBeFalse();
    });

    it('contains only the devices own live cameras and ROIs of active tables', function () {
        [$org, $venue, $device, $edge] = cfgWorld();
        $other = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]));
        [$mine, $deleted] = [cfgCamera($venue, $device, ['name' => 'mine']), cfgCamera($venue, $device, ['name' => 'deleted'])];
        cfgCamera($venue, $other, ['name' => 'not mine']);
        [, $foreignVenue, $foreignDevice] = cfgWorld();
        cfgCamera($foreignVenue, $foreignDevice, ['name' => 'foreign org']);
        $deleted->delete();

        [$active, $inactive, $retired] = [cfgTable($venue), cfgTable($venue, ['is_active' => false]), cfgTable($venue)];
        Tenant::withoutScope(function () use ($org, $mine, $active, $inactive, $retired) {
            foreach ([[$active, true], [$inactive, true], [$retired, false]] as [$t, $isActive]) {
                TableRoi::create(['organization_id' => $org->id, 'camera_id' => $mine->id, 'table_id' => $t->id, 'polygon' => CFG_POLY, 'is_active' => $isActive]);
            }
        });

        $cameras = $this->getJson('/api/edge/v1/config', $edge)->assertOk()->json('data.cameras');

        expect(collect($cameras)->pluck('name')->all())->toBe(['mine'])
            ->and(collect($cameras[0]['rois'])->pluck('table_id')->all())->toBe([$active->id]);
    });

    it('requires a valid, enabled device', function () {
        [, , $device, $edge, $owner] = cfgWorld();

        $this->getJson('/api/edge/v1/config')->assertUnauthorized();
        $this->getJson('/api/edge/v1/config', ['Authorization' => $owner['Authorization']])->assertUnauthorized(); // a user token is not a device token

        $this->patchJson("/api/v1/edge-devices/{$device->id}", ['status' => 'disabled'], $owner)->assertOk();
        $this->getJson('/api/edge/v1/config', $edge)->assertForbidden()->assertJsonPath('error.code', 'device_not_activated');
    });

    it('never leaks the RTSP password into the application log', function () {
        [, $venue, $device, $edge] = cfgWorld();
        cfgCamera($venue, $device, ['rtsp_url_encrypted' => 'rtsp://admin:LEAK-ME-12345@10.0.0.5/s']);
        $log = storage_path('logs/laravel.log');
        $size = is_file($log) ? filesize($log) : 0;

        $this->getJson('/api/edge/v1/config', $edge)->assertOk();
        $this->getJson('/api/edge/v1/config', $edge + ['If-None-Match' => '"1"']);

        $written = is_file($log) ? (string) file_get_contents($log, false, null, $size) : '';
        expect($written)->not->toContain('LEAK-ME-12345');
    });
});

describe('GET /edge/v1/commands', function () {
    function cfgCommand(EdgeDevice $device, array $attrs = []): EdgeCommand
    {
        return Tenant::withoutScope(fn () => EdgeCommand::create($attrs + [
            'organization_id' => $device->organization_id, 'edge_device_id' => $device->id,
            'type' => 'snapshot', 'payload' => ['camera_id' => 1], 'status' => 'pending',
        ]));
    }

    it('delivers pending commands in order, marks them sent and does not repeat them', function () {
        [, , $device, $edge] = cfgWorld();
        $a = cfgCommand($device, ['type' => 'restart_camera', 'payload' => ['camera_id' => 11]]);
        $b = cfgCommand($device, ['type' => 'refresh_config', 'payload' => []]);

        $res = $this->getJson('/api/edge/v1/commands', $edge)->assertOk()->assertHeader('X-Server-Time');
        expect($res->json('data'))->toBe([
            ['id' => $a->id, 'type' => 'restart_camera', 'payload' => ['camera_id' => 11]],
            ['id' => $b->id, 'type' => 'refresh_config', 'payload' => []],
        ]);
        expect(json_decode($res->getContent())->data[1]->payload)->toBeObject(); // {} not []

        $stored = Tenant::withoutScope(fn () => EdgeCommand::find($a->id));
        expect($stored->status)->toBe('sent')->and($stored->sent_at)->not->toBeNull();
        $this->getJson('/api/edge/v1/commands', $edge)->assertOk()->assertJsonCount(0, 'data');
    });

    it('redelivers an unanswered command after two minutes', function () {
        [, , $device, $edge] = cfgWorld();
        $cmd = cfgCommand($device);

        $this->getJson('/api/edge/v1/commands', $edge)->assertJsonCount(1, 'data');
        $this->travel(119)->seconds();
        $this->getJson('/api/edge/v1/commands', $edge)->assertJsonCount(0, 'data');
        $this->travel(2)->seconds();
        $this->getJson('/api/edge/v1/commands', $edge)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $cmd->id);
    });

    it('expires commands older than an hour', function () {
        [, , $device, $edge] = cfgWorld();
        $old = cfgCommand($device);
        Tenant::withoutScope(fn () => EdgeCommand::whereKey($old->id)->update(['created_at' => now()->subMinutes(61)]));
        $fresh = cfgCommand($device);

        $this->getJson('/api/edge/v1/commands', $edge)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $fresh->id);

        $expired = Tenant::withoutScope(fn () => EdgeCommand::find($old->id));
        expect($expired->status)->toBe('failed')->and($expired->result)->toBe(['error' => 'expired'])->and($expired->done_at)->not->toBeNull();
    });

    it('returns at most 20 commands per poll', function () {
        [, , $device, $edge] = cfgWorld();
        foreach (range(1, 25) as $i) {
            cfgCommand($device);
        }

        $this->getJson('/api/edge/v1/commands', $edge)->assertJsonCount(20, 'data');
        $this->getJson('/api/edge/v1/commands', $edge)->assertJsonCount(5, 'data');
    });

    it('only shows commands of the calling device', function () {
        [$org, $venue, $device, $edge] = cfgWorld();
        $other = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]));
        [, , $foreign] = cfgWorld();
        cfgCommand($other);
        cfgCommand($foreign);
        $mine = cfgCommand($device);

        $this->getJson('/api/edge/v1/commands', $edge)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mine->id);
    });

    it('carries a dashboard request to the agent and back (snapshot round trip)', function () {
        [, $venue, $device, $edge, $owner] = cfgWorld();
        $camera = cfgCamera($venue, $device);

        $queued = $this->postJson("/api/v1/cameras/{$camera->id}/snapshot", [], $owner)->assertStatus(202)->json('data.command_id');
        $this->getJson('/api/edge/v1/commands', $edge)->assertJsonPath('data.0.id', $queued)->assertJsonPath('data.0.type', 'snapshot')->assertJsonPath('data.0.payload.camera_id', $camera->id);
        $this->postJson("/api/edge/v1/commands/$queued/result", ['status' => 'done', 'result' => ['bytes' => 120000]], $edge)->assertOk()->assertJsonPath('data.status', 'done');

        $cmd = Tenant::withoutScope(fn () => EdgeCommand::find($queued));
        expect($cmd->status)->toBe('done')->and($cmd->result)->toBe(['bytes' => 120000])->and($cmd->done_at)->not->toBeNull();
    });
});

describe('POST /edge/v1/commands/{id}/result', function () {
    it('accepts done and failed, is idempotent and refuses a contradicting repeat', function () {
        [, , $device, $edge] = cfgWorld();
        $cmd = cfgCommand($device);

        $this->postJson("/api/edge/v1/commands/{$cmd->id}/result", ['status' => 'failed', 'result' => ['error' => 'camera offline']], $edge)->assertOk()->assertJsonPath('data.status', 'failed');
        $this->postJson("/api/edge/v1/commands/{$cmd->id}/result", ['status' => 'failed'], $edge)->assertOk(); // retry after a lost response
        $this->postJson("/api/edge/v1/commands/{$cmd->id}/result", ['status' => 'done'], $edge)->assertStatus(409)->assertJsonPath('error.code', 'conflict');

        $stored = Tenant::withoutScope(fn () => EdgeCommand::find($cmd->id));
        expect($stored->status)->toBe('failed')->and($stored->result)->toBe(['error' => 'camera offline']);
    });

    it('works for a pending command too (agent answers before the next poll)', function () {
        [, , $device, $edge] = cfgWorld();
        $cmd = cfgCommand($device);

        $this->postJson("/api/edge/v1/commands/{$cmd->id}/result", ['status' => 'done'], $edge)->assertOk();
        $this->getJson('/api/edge/v1/commands', $edge)->assertJsonCount(0, 'data');
    });

    it('validates the status and the size of the result', function () {
        [, , $device, $edge] = cfgWorld();
        $cmd = cfgCommand($device);
        $url = "/api/edge/v1/commands/{$cmd->id}/result";

        $this->postJson($url, [], $edge)->assertStatus(422)->assertJsonValidationErrorFor('status', 'error.details');
        $this->postJson($url, ['status' => 'pending'], $edge)->assertStatus(422);
        $this->postJson($url, ['status' => 'done', 'result' => 'text'], $edge)->assertStatus(422);
        $this->postJson($url, ['status' => 'done', 'result' => ['log' => str_repeat('x', 20000)]], $edge)->assertStatus(422)->assertJsonValidationErrorFor('result', 'error.details');
        expect(Tenant::withoutScope(fn () => EdgeCommand::find($cmd->id)->status))->toBe('pending');
    });

    it('answers 404 for unknown commands and commands of other devices or organizations', function () {
        [$org, $venue, $device, $edge] = cfgWorld();
        $other = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]));
        [, , $foreign] = cfgWorld();

        foreach ([cfgCommand($other), cfgCommand($foreign)] as $cmd) {
            $this->postJson("/api/edge/v1/commands/{$cmd->id}/result", ['status' => 'done'], $edge)->assertNotFound();
            expect(Tenant::withoutScope(fn () => EdgeCommand::find($cmd->id)->status))->toBe('pending');
        }
        $this->postJson('/api/edge/v1/commands/999999/result', ['status' => 'done'], $edge)->assertNotFound();
        $this->postJson('/api/edge/v1/commands/abc/result', ['status' => 'done'], $edge)->assertNotFound();
        $this->postJson('/api/edge/v1/commands/1/result', ['status' => 'done'])->assertUnauthorized();
    });
});
