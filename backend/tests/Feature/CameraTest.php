<?php

use App\Enums\CommandType;
use App\Enums\Role;
use App\Http\Resources\CameraResource;
use App\Models\AuditLog;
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
use App\Services\Edge\SnapshotStorage;
use App\Support\Tenant;
use Database\Seeders\PlanSeeder;
use Illuminate\Support\Facades\Http;

const CAM_RTSP = 'rtsp://admin:s3cret-pass@192.168.1.20:554/stream1?token=abc123';
const CAM_SQUARE = [[0.1, 0.1], [0.4, 0.1], [0.4, 0.4], [0.1, 0.4]];
const CAM_OTHER_SQUARE = [[0.5, 0.5], [0.9, 0.5], [0.9, 0.9], [0.5, 0.9]];

function camCtx(Role $role = Role::Owner): array
{
    $org = Organization::factory()->create(['status' => 'active']);
    $venue = Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $org->id]));
    $device = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]));

    return [$org, $venue, $device, camHeaders($org, $venue, $role)];
}

function camHeaders(Organization $org, Venue $venue, Role $role = Role::Owner): array
{
    $user = User::factory()->create();
    Membership::factory()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'role' => $role, 'venue_id' => $role === Role::Owner ? null : $venue->id]);

    return ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Organization-Id' => (string) $org->id];
}

function camCamera(Venue $venue, EdgeDevice $device, array $attrs = []): Camera
{
    return Tenant::withoutScope(fn () => Camera::factory()->create(['edge_device_id' => $device->id, 'venue_id' => $venue->id, 'organization_id' => $venue->organization_id] + $attrs));
}

function camTable(Venue $venue, array $attrs = []): Table
{
    return Tenant::withoutScope(fn () => Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $venue->organization_id] + $attrs));
}

function camConfigVersion(EdgeDevice $device): int
{
    return Tenant::withoutScope(fn () => EdgeDevice::find($device->id)->config_version);
}

function camMinioUp(): bool
{
    try {
        SnapshotStorage::disk()->exists('healthcheck-'.uniqid());

        return true;
    } catch (Throwable) {
        return false;
    }
}

describe('camera CRUD', function () {
    it('creates a camera, encrypts and masks the CAM_RTSP URL, bumps config_version', function () {
        [$org, $venue, $device, $h] = camCtx();
        $before = camConfigVersion($device);

        $res = $this->postJson("/api/v1/venues/{$venue->id}/cameras", ['name' => 'Hall-1', 'edge_device_id' => $device->id, 'rtsp_url' => CAM_RTSP, 'fps_target' => 4], $h)
            ->assertCreated()
            ->assertJsonPath('data.name', 'Hall-1')
            ->assertJsonPath('data.source_type', 'rtsp')
            ->assertJsonPath('data.rtsp_url_masked', 'rtsp://***:***@192.168.1.20:554/...')
            ->assertJsonPath('data.fps_target', 4)
            ->assertJsonPath('data.status', 'unknown')
            ->assertJsonPath('data.snapshot_url', null)
            ->assertJsonPath('data.resolution', ['w' => null, 'h' => null])
            ->assertJsonMissingPath('data.rtsp_url');

        // The secret is nowhere in the response ...
        expect($res->getContent())->not->toContain('s3cret-pass')->not->toContain('abc123');

        // ... and not in the database as plain text, but it decrypts for the agent.
        $raw = DB::table('cameras')->where('id', $res->json('data.id'))->value('rtsp_url_encrypted');
        expect($raw)->not->toContain('s3cret-pass')->not->toContain('192.168.1.20');
        $camera = Tenant::withoutScope(fn () => Camera::find($res->json('data.id')));
        expect($camera->rtsp_url_encrypted)->toBe(CAM_RTSP)
            ->and(camConfigVersion($device))->toBe($before + 1);

        // Audit and list/show never contain the URL either.
        $log = AuditLog::withoutGlobalScopes()->where('action', 'camera.created')->where('organization_id', $org->id)->first();
        expect(json_encode($log->after))->not->toContain('s3cret')->not->toContain('rtsp://');
        foreach ([$this->getJson("/api/v1/venues/{$venue->id}/cameras", $h), $this->getJson("/api/v1/cameras/{$camera->id}", $h)] as $r) {
            $r->assertOk();
            expect($r->getContent())->not->toContain('s3cret-pass');
        }
    });

    it('masks any URL shape', function (?string $url, ?string $expected) {
        expect(CameraResource::maskUrl($url))->toBe($expected);
    })->with([
        'no credentials' => ['rtsp://192.168.1.20/live', 'rtsp://192.168.1.20/...'],
        'bare host' => ['rtsp://cam.local:8554/', 'rtsp://cam.local:8554'],
        'rtsps with user only' => ['rtsps://admin@cam.local/h264', 'rtsps://***:***@cam.local/...'],
        'garbage' => ['not a url', 'rtsp://***'],
        'null' => [null, null],
    ]);

    it('validates the payload', function (array $payload, string $field) {
        [, $venue, $device, $h] = camCtx();
        $base = ['name' => 'Cam', 'edge_device_id' => $device->id, 'rtsp_url' => 'rtsp://10.0.0.1/s'];

        $this->postJson("/api/v1/venues/{$venue->id}/cameras", $payload + $base, $h)
            ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')->assertJsonValidationErrorFor($field, 'error.details');
    })->with([
        'no name' => [['name' => ''], 'name'],
        'http url' => [['rtsp_url' => 'http://10.0.0.1/s'], 'rtsp_url'],
        'url with spaces' => [['rtsp_url' => 'rtsp://10.0.0.1/a b'], 'rtsp_url'],
        'fps too high' => [['fps_target' => 11], 'fps_target'],
        'fps zero' => [['fps_target' => 0], 'fps_target'],
        'bad source type' => [['source_type' => 'usb'], 'source_type'],
        'unknown device' => [['edge_device_id' => 999999], 'edge_device_id'],
    ]);

    it('requires rtsp_url for rtsp and file_path for file sources', function () {
        [, $venue, $device, $h] = camCtx();

        $this->postJson("/api/v1/venues/{$venue->id}/cameras", ['name' => 'C', 'edge_device_id' => $device->id], $h)->assertStatus(422)->assertJsonValidationErrorFor('rtsp_url', 'error.details');
        $this->postJson("/api/v1/venues/{$venue->id}/cameras", ['name' => 'C', 'edge_device_id' => $device->id, 'source_type' => 'file'], $h)->assertStatus(422)->assertJsonValidationErrorFor('file_path', 'error.details');

        $this->postJson("/api/v1/venues/{$venue->id}/cameras", ['name' => 'C', 'edge_device_id' => $device->id, 'source_type' => 'file', 'file_path' => '/data/demo.mp4'], $h)
            ->assertCreated()->assertJsonPath('data.rtsp_url_masked', null)->assertJsonPath('data.file_path', '/data/demo.mp4');
    });

    it('rejects a device of another venue or organization', function () {
        [$org, $venue, , $h] = camCtx();
        $otherVenue = Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $org->id]));
        $deviceElsewhere = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $otherVenue->id, 'organization_id' => $org->id]));
        [, , $foreign] = camCtx();

        foreach ([$deviceElsewhere, $foreign] as $d) {
            $this->postJson("/api/v1/venues/{$venue->id}/cameras", ['name' => 'C', 'edge_device_id' => $d->id, 'rtsp_url' => 'rtsp://10.0.0.1/s'], $h)
                ->assertStatus(422)->assertJsonValidationErrorFor('edge_device_id', 'error.details');
        }
    });

    it('updates a camera: keeps the URL when omitted, replaces it when sent, and audits without the secret', function () {
        [$org, $venue, $device, $h] = camCtx();
        $id = $this->postJson("/api/v1/venues/{$venue->id}/cameras", ['name' => 'A', 'edge_device_id' => $device->id, 'rtsp_url' => CAM_RTSP], $h)->json('data.id');
        $v0 = camConfigVersion($device);

        $this->patchJson("/api/v1/cameras/$id", ['name' => 'B', 'fps_target' => 2], $h)->assertOk()->assertJsonPath('data.name', 'B')->assertJsonPath('data.rtsp_url_masked', 'rtsp://***:***@192.168.1.20:554/...');
        expect(Tenant::withoutScope(fn () => Camera::find($id)->rtsp_url_encrypted))->toBe(CAM_RTSP)->and(camConfigVersion($device))->toBe($v0 + 1);

        $this->patchJson("/api/v1/cameras/$id", ['rtsp_url' => 'rtsp://root:other@10.1.1.1/x'], $h)->assertOk()->assertJsonPath('data.rtsp_url_masked', 'rtsp://***:***@10.1.1.1/...');
        expect(Tenant::withoutScope(fn () => Camera::find($id)->rtsp_url_encrypted))->toBe('rtsp://root:other@10.1.1.1/x')->and(camConfigVersion($device))->toBe($v0 + 2);

        $log = AuditLog::withoutGlobalScopes()->where('action', 'camera.updated')->where('organization_id', $org->id)->orderByDesc('id')->first();
        expect($log->after)->toBe(['rtsp_url_changed' => true]);
        foreach (AuditLog::withoutGlobalScopes()->where('organization_id', $org->id)->get() as $entry) {
            expect(json_encode([$entry->before, $entry->after]))->not->toContain('other@')->not->toContain('s3cret');
        }

        // No-op patch does not bump the version.
        $this->patchJson("/api/v1/cameras/$id", ['name' => 'B'], $h)->assertOk();
        expect(camConfigVersion($device))->toBe($v0 + 2);
    });

    it('switches source type and clears the other source', function () {
        [, $venue, $device, $h] = camCtx();
        $id = $this->postJson("/api/v1/venues/{$venue->id}/cameras", ['name' => 'A', 'edge_device_id' => $device->id, 'rtsp_url' => CAM_RTSP], $h)->json('data.id');

        $this->patchJson("/api/v1/cameras/$id", ['source_type' => 'file'], $h)->assertStatus(422)->assertJsonValidationErrorFor('file_path', 'error.details');
        $this->patchJson("/api/v1/cameras/$id", ['source_type' => 'file', 'file_path' => '/data/a.mp4'], $h)->assertOk()->assertJsonPath('data.rtsp_url_masked', null);
        expect(Tenant::withoutScope(fn () => Camera::find($id)->rtsp_url_encrypted))->toBeNull();
    });

    it('moves a camera to another device and bumps both devices', function () {
        [$org, $venue, $device, $h] = camCtx();
        $second = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]));
        $camera = camCamera($venue, $device);
        [$a, $b] = [camConfigVersion($device), camConfigVersion($second)];

        $this->patchJson("/api/v1/cameras/{$camera->id}", ['edge_device_id' => $second->id], $h)->assertOk()->assertJsonPath('data.edge_device_id', $second->id);

        expect(camConfigVersion($device))->toBe($a + 1)->and(camConfigVersion($second))->toBe($b + 1);
    });

    it('deletes a camera together with its ROIs and areas', function () {
        [, $venue, $device, $h] = camCtx();
        $camera = camCamera($venue, $device);
        $table = camTable($venue);
        $this->putJson("/api/v1/cameras/{$camera->id}/rois", [['table_id' => $table->id, 'polygon' => CAM_SQUARE]], $h)->assertOk();
        $this->putJson("/api/v1/cameras/{$camera->id}/areas", [['type' => 'ignore_area', 'name' => 'Bar', 'geometry' => ['polygon' => CAM_SQUARE]]], $h)->assertOk();
        $v = camConfigVersion($device);

        $this->deleteJson("/api/v1/cameras/{$camera->id}", [], $h)->assertNoContent();

        expect(Tenant::withoutScope(fn () => Camera::find($camera->id)))->toBeNull()
            ->and(Tenant::withoutScope(fn () => TableRoi::where('camera_id', $camera->id)->count()))->toBe(0)
            ->and(Tenant::withoutScope(fn () => CameraArea::where('camera_id', $camera->id)->count()))->toBe(0)
            ->and(camConfigVersion($device))->toBe($v + 1);
        $this->getJson("/api/v1/cameras/{$camera->id}", $h)->assertNotFound();
    });

    it('is limited to owner, manager and installer', function (Role $role, bool $allowed) {
        [$org, $venue, $device] = camCtx();
        $h = camHeaders($org, $venue, $role);

        $res = $this->postJson("/api/v1/venues/{$venue->id}/cameras", ['name' => 'C', 'edge_device_id' => $device->id, 'rtsp_url' => 'rtsp://10.0.0.1/s'], $h);
        $allowed ? $res->assertCreated() : $res->assertForbidden();
        $list = $this->getJson("/api/v1/venues/{$venue->id}/cameras", $h);
        $allowed ? $list->assertOk() : $list->assertForbidden();
    })->with([
        'owner' => [Role::Owner, true], 'manager' => [Role::Manager, true], 'installer' => [Role::Installer, true],
        'host' => [Role::Host, false], 'waiter' => [Role::Waiter, false],
    ]);

    it('enforces max_cameras with 402 {limit, current}', function () {
        $this->seed(PlanSeeder::class);
        [$org, $venue, $device, $h] = camCtx();
        $org->update(['plan_id' => Plan::factory()->create(['limits' => ['max_cameras' => 1] + Plan::where('code', 'network')->first()->limits])->id]);

        $this->postJson("/api/v1/venues/{$venue->id}/cameras", ['name' => 'One', 'edge_device_id' => $device->id, 'rtsp_url' => 'rtsp://10.0.0.1/s'], $h)->assertCreated();
        $this->postJson("/api/v1/venues/{$venue->id}/cameras", ['name' => 'Two', 'edge_device_id' => $device->id, 'rtsp_url' => 'rtsp://10.0.0.2/s'], $h)
            ->assertStatus(402)->assertJsonPath('error.code', 'plan_limit_reached')->assertJsonPath('error.details.limit', 1)->assertJsonPath('error.details.current', 1);
    });
});

describe('ROI', function () {
    it('replaces the set of ROIs, versions changes and bumps config_version only on change', function () {
        [$org, $venue, $device, $h] = camCtx();
        $camera = camCamera($venue, $device);
        [$t1, $t2, $t3] = [camTable($venue), camTable($venue), camTable($venue)];
        $v0 = camConfigVersion($device);

        // Create two.
        $res = $this->putJson("/api/v1/cameras/{$camera->id}/rois", [
            ['table_id' => $t1->id, 'polygon' => CAM_SQUARE],
            ['table_id' => $t2->id, 'polygon' => CAM_OTHER_SQUARE],
        ], $h)->assertOk();
        expect($res->json('data'))->toHaveCount(2)->and(collect($res->json('data'))->pluck('version')->all())->toBe([1, 1])
            ->and(camConfigVersion($device))->toBe($v0 + 1);

        // Same set again: nothing changes, version stays.
        $this->putJson("/api/v1/cameras/{$camera->id}/rois", [
            ['table_id' => $t1->id, 'polygon' => CAM_SQUARE],
            ['table_id' => $t2->id, 'polygon' => CAM_OTHER_SQUARE],
        ], $h)->assertOk();
        expect(camConfigVersion($device))->toBe($v0 + 1);

        // Move t1, drop t2, add t3.
        $moved = [[0.2, 0.2], [0.45, 0.2], [0.45, 0.45], [0.2, 0.45]];
        $res = $this->putJson("/api/v1/cameras/{$camera->id}/rois", [
            ['table_id' => $t1->id, 'polygon' => $moved],
            ['table_id' => $t3->id, 'polygon' => CAM_OTHER_SQUARE],
        ], $h)->assertOk();
        $byTable = collect($res->json('data'))->keyBy('table_id');
        expect($byTable->keys()->all())->toEqualCanonicalizing([$t1->id, $t3->id])
            ->and($byTable[$t1->id]['version'])->toBe(2)
            ->and($byTable[$t1->id]['polygon'])->toBe($moved)
            ->and(camConfigVersion($device))->toBe($v0 + 2);
        $retired = Tenant::withoutScope(fn () => TableRoi::where('camera_id', $camera->id)->where('table_id', $t2->id)->first());
        expect($retired->is_active)->toBeFalse();

        // Re-adding the retired table starts a new version; the unique (camera, table) rule only covers active rows.
        $this->putJson("/api/v1/cameras/{$camera->id}/rois", [['table_id' => $t2->id, 'polygon' => CAM_SQUARE]], $h)->assertOk()->assertJsonPath('data.0.version', 2);
        expect(Tenant::withoutScope(fn () => TableRoi::where('camera_id', $camera->id)->where('is_active', true)->count()))->toBe(1);

        $this->getJson("/api/v1/cameras/{$camera->id}/rois", $h)->assertOk()->assertJsonCount(1, 'data');
        expect(AuditLog::withoutGlobalScopes()->where('action', 'camera.rois_updated')->where('organization_id', $org->id)->count())->toBe(3);
    });

    it('accepts the body under "items" and an empty set that clears everything', function () {
        [, $venue, $device, $h] = camCtx();
        $camera = camCamera($venue, $device);
        $table = camTable($venue);

        $this->putJson("/api/v1/cameras/{$camera->id}/rois", ['items' => [['table_id' => $table->id, 'polygon' => CAM_SQUARE]]], $h)->assertOk()->assertJsonCount(1, 'data');
        $this->putJson("/api/v1/cameras/{$camera->id}/rois", [], $h)->assertOk()->assertJsonCount(0, 'data');
    });

    it('rejects invalid geometry with field-level errors', function (array $polygon, string $messageKey) {
        [, $venue, $device, $h] = camCtx();
        $camera = camCamera($venue, $device);
        $table = camTable($venue);
        $v0 = camConfigVersion($device);

        $res = $this->putJson("/api/v1/cameras/{$camera->id}/rois", [['table_id' => $table->id, 'polygon' => $polygon]], $h)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');
        expect($res->json('error.details')['items.0.polygon'][0])->toBe(__("validation.polygon.$messageKey"));
        expect(camConfigVersion($device))->toBe($v0)->and(Tenant::withoutScope(fn () => TableRoi::count()))->toBe(0);
    })->with([
        'two points' => [[[0.1, 0.1], [0.5, 0.5]], 'points'],
        'out of range' => [[[0.1, 0.1], [1.2, 0.1], [0.5, 0.5]], 'range'],
        'pixels instead of fractions' => [[[100, 100], [400, 100], [400, 400]], 'range'],
        'bow tie' => [[[0.1, 0.1], [0.5, 0.5], [0.5, 0.1], [0.1, 0.5]], 'self_intersection'],
        'repeated vertex' => [[[0.1, 0.1], [0.5, 0.1], [0.5, 0.5], [0.5, 0.1]], 'duplicate'],
        'sliver' => [[[0.1, 0.1], [0.1004, 0.1], [0.1, 0.1004]], 'area'],
    ]);

    it('rejects identical ROIs of different tables and duplicate tables', function () {
        [, $venue, $device, $h] = camCtx();
        $camera = camCamera($venue, $device);
        [$a, $b] = [camTable($venue), camTable($venue)];

        $this->putJson("/api/v1/cameras/{$camera->id}/rois", [
            ['table_id' => $a->id, 'polygon' => CAM_SQUARE],
            ['table_id' => $b->id, 'polygon' => array_reverse(CAM_SQUARE)], // same region, other winding
        ], $h)->assertStatus(422)->assertJsonValidationErrorFor('items.1.polygon', 'error.details');

        $this->putJson("/api/v1/cameras/{$camera->id}/rois", [
            ['table_id' => $a->id, 'polygon' => CAM_SQUARE],
            ['table_id' => $a->id, 'polygon' => CAM_OTHER_SQUARE],
        ], $h)->assertStatus(422)->assertJsonValidationErrorFor('items.1.table_id', 'error.details');
    });

    it('rejects tables of another venue, another organization and deleted tables', function () {
        [$org, $venue, $device, $h] = camCtx();
        $camera = camCamera($venue, $device);
        $otherVenue = Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $org->id]));
        [, $foreignVenue] = camCtx();
        $deleted = camTable($venue);
        $deleted->delete();

        foreach ([camTable($otherVenue), camTable($foreignVenue), $deleted] as $table) {
            $this->putJson("/api/v1/cameras/{$camera->id}/rois", [['table_id' => $table->id, 'polygon' => CAM_SQUARE]], $h)
                ->assertStatus(422)->assertJsonValidationErrorFor('items.0.table_id', 'error.details');
        }
    });

    it('requires the venue.devices permission', function (Role $role, bool $allowed) {
        [$org, $venue, $device] = camCtx();
        $camera = camCamera($venue, $device);
        $h = camHeaders($org, $venue, $role);

        $put = $this->putJson("/api/v1/cameras/{$camera->id}/rois", [], $h);
        $allowed ? $put->assertOk() : $put->assertForbidden();
        $get = $this->getJson("/api/v1/cameras/{$camera->id}/rois", $h);
        $allowed ? $get->assertOk() : $get->assertForbidden();
    })->with([
        'installer' => [Role::Installer, true], 'manager' => [Role::Manager, true], 'host' => [Role::Host, false], 'waiter' => [Role::Waiter, false],
    ]);
});

describe('areas', function () {
    it('creates, updates in place by id, removes and bumps config_version on change only', function () {
        [, $venue, $device, $h] = camCtx();
        $camera = camCamera($venue, $device);
        $v0 = camConfigVersion($device);
        $line = ['p1' => [0.1, 0.9], 'p2' => [0.4, 0.9], 'in_side' => 'left'];

        $res = $this->putJson("/api/v1/cameras/{$camera->id}/areas", [
            ['type' => 'entrance_line', 'name' => 'Door', 'geometry' => $line],
            ['type' => 'queue_area', 'name' => 'Queue', 'geometry' => ['polygon' => CAM_SQUARE]],
        ], $h)->assertOk()->assertJsonCount(2, 'data');
        [$door, $queue] = $res->json('data');
        expect($door['geometry'])->toBe($line)->and(camConfigVersion($device))->toBe($v0 + 1);

        // Unchanged: same ids, no bump.
        $this->putJson("/api/v1/cameras/{$camera->id}/areas", [
            ['id' => $door['id']] + ['type' => 'entrance_line', 'name' => 'Door', 'geometry' => $line],
            ['id' => $queue['id']] + ['type' => 'queue_area', 'name' => 'Queue', 'geometry' => ['polygon' => CAM_SQUARE]],
        ], $h)->assertOk()->assertJsonPath('data.0.id', $door['id'])->assertJsonPath('data.1.id', $queue['id']);
        expect(camConfigVersion($device))->toBe($v0 + 1);

        // Rename the door (same id), drop the queue, add an ignore area.
        $res = $this->putJson("/api/v1/cameras/{$camera->id}/areas", [
            ['id' => $door['id'], 'type' => 'entrance_line', 'name' => 'Main door', 'geometry' => ['in_side' => 'right'] + $line],
            ['type' => 'ignore_area', 'name' => 'Bar', 'geometry' => ['polygon' => CAM_OTHER_SQUARE]],
        ], $h)->assertOk()->assertJsonCount(2, 'data');
        expect($res->json('data.0.id'))->toBe($door['id'])->and($res->json('data.0.name'))->toBe('Main door')->and($res->json('data.0.geometry.in_side'))->toBe('right')
            ->and(collect($res->json('data'))->pluck('id')->contains($queue['id']))->toBeFalse()
            ->and(camConfigVersion($device))->toBe($v0 + 2);

        $this->getJson("/api/v1/cameras/{$camera->id}/areas", $h)->assertOk()->assertJsonCount(2, 'data');
        $this->putJson("/api/v1/cameras/{$camera->id}/areas", [], $h)->assertOk()->assertJsonCount(0, 'data');
    });

    it('validates area geometry by type', function (array $item, string $field) {
        [, $venue, $device, $h] = camCtx();
        $camera = camCamera($venue, $device);

        $this->putJson("/api/v1/cameras/{$camera->id}/areas", [$item], $h)
            ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')->assertJsonValidationErrorFor($field, 'error.details');
    })->with([
        'unknown type' => [['type' => 'wall', 'name' => 'x', 'geometry' => ['polygon' => CAM_SQUARE]], 'items.0.type'],
        'no name' => [['type' => 'queue_area', 'name' => '', 'geometry' => ['polygon' => CAM_SQUARE]], 'items.0.name'],
        'line without side' => [['type' => 'entrance_line', 'name' => 'x', 'geometry' => ['p1' => [0.1, 0.9], 'p2' => [0.4, 0.9]]], 'items.0.geometry.in_side'],
        'line bad side' => [['type' => 'entrance_line', 'name' => 'x', 'geometry' => ['p1' => [0.1, 0.9], 'p2' => [0.4, 0.9], 'in_side' => 'up']], 'items.0.geometry.in_side'],
        'line out of range' => [['type' => 'entrance_line', 'name' => 'x', 'geometry' => ['p1' => [0.1, 1.9], 'p2' => [0.4, 0.9], 'in_side' => 'left']], 'items.0.geometry.p1'],
        'zero-length line' => [['type' => 'entrance_line', 'name' => 'x', 'geometry' => ['p1' => [0.1, 0.9], 'p2' => [0.1, 0.9], 'in_side' => 'left']], 'items.0.geometry.p2'],
        'polygon area with a line geometry' => [['type' => 'queue_area', 'name' => 'x', 'geometry' => ['p1' => [0.1, 0.1], 'p2' => [0.2, 0.2], 'in_side' => 'left']], 'items.0.geometry.polygon'],
        'self-intersecting polygon' => [['type' => 'ignore_area', 'name' => 'x', 'geometry' => ['polygon' => [[0.1, 0.1], [0.5, 0.5], [0.5, 0.1], [0.1, 0.5]]]], 'items.0.geometry.polygon'],
        'area id of another camera' => [['id' => 999999, 'type' => 'queue_area', 'name' => 'x', 'geometry' => ['polygon' => CAM_SQUARE]], 'items.0.id'],
    ]);
});

describe('snapshot and test commands', function () {
    it('queues a snapshot command for the cameras device and does not duplicate it', function () {
        [$org, $venue, $device, $h] = camCtx();
        $camera = camCamera($venue, $device);

        $first = $this->postJson("/api/v1/cameras/{$camera->id}/snapshot", [], $h)->assertStatus(202)->assertJsonPath('data.type', 'snapshot')->assertJsonPath('data.status', 'pending');
        $again = $this->postJson("/api/v1/cameras/{$camera->id}/snapshot", [], $h)->assertStatus(202);

        expect($again->json('data.command_id'))->toBe($first->json('data.command_id'));
        $cmd = Tenant::withoutScope(fn () => EdgeCommand::find($first->json('data.command_id')));
        expect($cmd->type)->toBe(CommandType::Snapshot)->and($cmd->payload)->toBe(['camera_id' => $camera->id])->and($cmd->edge_device_id)->toBe($device->id)
            ->and($cmd->organization_id)->toBe($org->id)->and($cmd->created_by)->not->toBeNull()
            ->and(Tenant::withoutScope(fn () => EdgeCommand::count()))->toBe(1);
    });

    it('queues test_camera separately from snapshot commands', function () {
        [, $venue, $device, $h] = camCtx();
        $camera = camCamera($venue, $device);
        $other = camCamera($venue, $device);

        $this->postJson("/api/v1/cameras/{$camera->id}/snapshot", [], $h)->assertStatus(202);
        $this->postJson("/api/v1/cameras/{$camera->id}/test", [], $h)->assertStatus(202)->assertJsonPath('data.type', 'test_camera');
        $this->postJson("/api/v1/cameras/{$other->id}/test", [], $h)->assertStatus(202);

        expect(Tenant::withoutScope(fn () => EdgeCommand::count()))->toBe(3);
    });

    it('answers 404 for a camera without snapshot and a pre-signed URL for one with it', function () {
        [, $venue, $device, $h] = camCtx();
        $camera = camCamera($venue, $device);
        $this->getJson("/api/v1/cameras/{$camera->id}/snapshot", $h)->assertNotFound();

        $camera->forceFill(['snapshot_path' => "snapshots/{$camera->organization_id}/{$camera->id}.jpg", 'snapshot_at' => '2026-11-15 14:00:00'])->save();
        $res = $this->getJson("/api/v1/cameras/{$camera->id}/snapshot", $h)->assertOk()->assertJsonPath('data.taken_at', '2026-11-15T14:00:00Z');

        parse_str((string) parse_url($res->json('data.url'), PHP_URL_QUERY), $q);
        expect($res->json('data.url'))->toContain("snapshots/{$camera->organization_id}/{$camera->id}.jpg")
            ->and((int) ($q['X-Amz-Expires'] ?? 0))->toBeBetween(299, 300);   // the SDK subtracts its own time(): a second may tick in between
        $this->getJson("/api/v1/cameras/{$camera->id}", $h)->assertJsonPath('data.snapshot_url', fn ($url) => str_contains($url, 'X-Amz-Signature'));
    });

    it('hands a pre-signed PUT to the agent only for its own cameras', function () {
        [$org, $venue, $device] = camCtx();
        $camera = camCamera($venue, $device);
        $token = camEdgeToken($device);
        [, $foreignVenue, $foreignDevice] = camCtx();
        $foreignCamera = camCamera($foreignVenue, $foreignDevice);
        $otherDeviceCamera = camCamera($venue, Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id])));

        $res = $this->postJson('/api/edge/v1/snapshots', ['camera_id' => $camera->id], $token)->assertOk()->assertHeader('X-Server-Time');
        expect($res->json('data.upload_url'))->toContain("snapshots/{$org->id}/{$camera->id}.jpg")->toContain('X-Amz-Signature')
            ->and($res->json('data.max_bytes'))->toBe(512000);

        $this->postJson('/api/edge/v1/snapshots', ['camera_id' => $foreignCamera->id], $token)->assertNotFound();
        $this->postJson('/api/edge/v1/snapshots', ['camera_id' => $otherDeviceCamera->id], $token)->assertNotFound();
        $this->postJson('/api/edge/v1/snapshots', [], $token)->assertStatus(422);
        $this->postJson('/api/edge/v1/snapshots/complete', ['camera_id' => $foreignCamera->id], $token)->assertNotFound();
        $this->postJson('/api/edge/v1/snapshots', ['camera_id' => $camera->id])->assertUnauthorized();
    });

    it('completes the round trip through real object storage and rejects bad uploads', function () {
        if (! camMinioUp()) {
            $this->markTestSkipped('MinIO / S3 is not reachable.');
        }
        [$org, $venue, $device, $h] = camCtx();
        $camera = camCamera($venue, $device);
        $token = camEdgeToken($device);
        $jpeg = "\xFF\xD8\xFF\xE0".str_repeat('x', 2000);

        // Nothing uploaded yet.
        $this->postJson('/api/edge/v1/snapshots/complete', ['camera_id' => $camera->id], $token)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

        // Upload through the pre-signed URL and publish.
        $target = $this->postJson('/api/edge/v1/snapshots', ['camera_id' => $camera->id], $token)->json('data');
        Http::withHeaders((array) $target['headers'])->withBody($jpeg, 'image/jpeg')->put($target['upload_url'])->throw();
        $this->postJson('/api/edge/v1/snapshots/complete', ['camera_id' => $camera->id], $token)->assertOk();

        $url = $this->getJson("/api/v1/cameras/{$camera->id}/snapshot", $h)->assertOk()->json('data.url');
        expect(Http::get($url)->body())->toBe($jpeg);

        // Not a JPEG -> rejected and removed.
        $target = $this->postJson('/api/edge/v1/snapshots', ['camera_id' => $camera->id], $token)->json('data');
        Http::withHeaders((array) $target['headers'])->withBody('GIF89a-not-jpeg', 'image/jpeg')->put($target['upload_url'])->throw();
        $this->postJson('/api/edge/v1/snapshots/complete', ['camera_id' => $camera->id], $token)->assertStatus(422);
        expect(SnapshotStorage::disk()->exists(SnapshotStorage::path($camera)))->toBeFalse();

        // Too big -> rejected.
        $target = $this->postJson('/api/edge/v1/snapshots', ['camera_id' => $camera->id], $token)->json('data');
        Http::withHeaders((array) $target['headers'])->withBody("\xFF\xD8\xFF".str_repeat('y', 600000), 'image/jpeg')->put($target['upload_url'])->throw();
        $this->postJson('/api/edge/v1/snapshots/complete', ['camera_id' => $camera->id], $token)->assertStatus(422);
        expect(SnapshotStorage::disk()->exists(SnapshotStorage::path($camera)))->toBeFalse();

        SnapshotStorage::disk()->delete(SnapshotStorage::path($camera));
    });
});

/** Activates the device through the real flow and returns the Bearer header. */
function camEdgeToken(EdgeDevice $device): array
{
    $code = app(DeviceActivation::class)->issueCode($device);
    $token = test()->postJson('/api/edge/v1/activate', ['activation_code' => $code])->assertOk()->json('data.device_token');

    return ['Authorization' => 'Bearer '.$token];
}
