<?php

use App\Enums\EventSource;
use App\Enums\EventType;
use App\Enums\Role;
use App\Models\Camera;
use App\Models\CameraArea;
use App\Models\EdgeDevice;
use App\Models\FlowCount;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Table;
use App\Models\TableEvent;
use App\Models\User;
use App\Models\Venue;
use App\Services\Edge\DeviceActivation;
use App\Support\Tenant;
use App\Support\VenueDefaults;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/** @return array{0: Organization, 1: Venue, 2: Camera, 3: array<string, string>, 4: array<string, string>} org, venue, camera, edge headers, owner headers */
function flWorld(): array
{
    $org = Organization::factory()->create(['status' => 'active']);
    $venue = Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $org->id, 'settings' => VenueDefaults::settings(), 'privacy' => VenueDefaults::privacy()]));
    $device = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]));
    $camera = Tenant::withoutScope(fn () => Camera::factory()->create(['edge_device_id' => $device->id, 'venue_id' => $venue->id, 'organization_id' => $org->id]));
    $token = test()->postJson('/api/edge/v1/activate', ['activation_code' => app(DeviceActivation::class)->issueCode($device)])->assertOk()->json('data.device_token');
    $owner = User::factory()->create();
    Membership::factory()->create(['user_id' => $owner->id, 'organization_id' => $org->id, 'role' => Role::Owner]);

    return [$org, $venue, $camera, ['Authorization' => 'Bearer '.$token], ['Authorization' => 'Bearer '.$owner->createToken('t')->plainTextToken, 'X-Organization-Id' => (string) $org->id]];
}

function flArea(Camera $camera, string $type = 'queue_area'): CameraArea
{
    $geometry = $type === 'entrance_line' ? ['p1' => [0.1, 0.9], 'p2' => [0.4, 0.9], 'in_side' => 'left'] : ['polygon' => [[0.1, 0.1], [0.5, 0.1], [0.5, 0.5]]];

    return Tenant::withoutScope(fn () => CameraArea::create(['organization_id' => $camera->organization_id, 'camera_id' => $camera->id, 'type' => $type, 'name' => $type, 'geometry' => $geometry]));
}

/** @param  array<string, mixed>  $over */
function flItem(Camera $camera, ?CameraArea $area, string $bucket, array $over = []): array
{
    return $over + ['camera_id' => $camera->id, 'area_id' => $area?->id, 'bucket_start' => $bucket, 'in' => 2, 'out' => 1, 'present_avg' => 4.2, 'present_max' => 6, 'queue_avg' => 1.5, 'queue_max' => 3];
}

function flRows(): int
{
    return FlowCount::withoutGlobalScopes()->count();
}

function flEvent(Venue $venue, string $at): void
{
    Tenant::withoutScope(fn () => TableEvent::create([
        'uuid' => (string) Str::uuid(), 'organization_id' => $venue->organization_id, 'venue_id' => $venue->id, 'table_id' => null,
        'type' => EventType::TableCleaned, 'source' => EventSource::Ai, 'occurred_at' => $at, 'payload' => [],
    ]));
}

function flTable(Venue $venue): void
{
    Tenant::withoutScope(fn () => Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $venue->organization_id, 'status' => 'free', 'status_since' => now()->subDay()]));
}

describe('POST /edge/v1/flow', function () {
    it('upserts: sending the same bucket twice does not double the values', function () {
        $this->travelTo(CarbonImmutable::parse('2026-11-15T14:00:30Z'));
        [, , $camera, $edge] = flWorld();
        $area = flArea($camera, 'entrance_line');
        $body = ['items' => [flItem($camera, $area, '2026-11-15T13:58:00Z'), flItem($camera, null, '2026-11-15T13:58:00Z')]];

        $this->postJson('/api/edge/v1/flow', $body, $edge)->assertOk()->assertJsonPath('data.accepted', 2)->assertJsonPath('data.rejected', []);
        $this->postJson('/api/edge/v1/flow', $body, $edge)->assertOk()->assertJsonPath('data.accepted', 2);

        expect(flRows())->toBe(2);
        $row = FlowCount::withoutGlobalScopes()->where('area_id', $area->id)->first();
        expect($row->in_count)->toBe(2)->and($row->out_count)->toBe(1)->and($row->present_max)->toBe(6)->and($row->queue_max)->toBe(3)
            ->and($row->bucket_start->toIso8601ZuluString())->toBe('2026-11-15T13:58:00Z');
    });

    it('overwrites a bucket with the newer values and keeps the last duplicate of one request', function () {
        $this->travelTo(CarbonImmutable::parse('2026-11-15T14:00:30Z'));
        [, , $camera, $edge] = flWorld();

        $this->postJson('/api/edge/v1/flow', ['items' => [flItem($camera, null, '2026-11-15T13:58:00Z')]], $edge)->assertOk();
        $this->postJson('/api/edge/v1/flow', ['items' => [
            flItem($camera, null, '2026-11-15T13:58:00Z', ['in' => 3]),
            flItem($camera, null, '2026-11-15T13:58:00Z', ['in' => 5, 'out' => 4, 'queue_avg' => null, 'queue_max' => null]),
        ]], $edge)->assertOk()->assertJsonPath('data.accepted', 1);

        $row = FlowCount::withoutGlobalScopes()->sole();
        expect($row->in_count)->toBe(5)->and($row->out_count)->toBe(4)->and($row->queue_avg)->toBeNull()->and($row->queue_max)->toBeNull();
    });

    it('rounds the bucket start down to the minute', function () {
        $this->travelTo(CarbonImmutable::parse('2026-11-15T14:00:30Z'));
        [, , $camera, $edge] = flWorld();

        $this->postJson('/api/edge/v1/flow', ['items' => [flItem($camera, null, '2026-11-15T13:58:41Z')]], $edge)->assertOk();
        $this->postJson('/api/edge/v1/flow', ['items' => [flItem($camera, null, '2026-11-15T13:58:05Z')]], $edge)->assertOk();

        expect(flRows())->toBe(1)->and(FlowCount::withoutGlobalScopes()->first()->bucket_start->toIso8601ZuluString())->toBe('2026-11-15T13:58:00Z');
    });

    it('rejects bad items one by one and accepts the rest', function () {
        $this->travelTo(CarbonImmutable::parse('2026-11-15T14:00:30Z'));
        [, , $camera, $edge] = flWorld();
        [, , $otherCamera] = flWorld();
        $otherArea = flArea($otherCamera);

        $response = $this->postJson('/api/edge/v1/flow', ['items' => [
            flItem($camera, null, '2026-11-15T13:58:00Z'),                       // 0 ok
            flItem($otherCamera, null, '2026-11-15T13:58:00Z'),                  // 1 foreign camera
            flItem($camera, $otherArea, '2026-11-15T13:58:00Z'),                 // 2 foreign area
            flItem($camera, null, '2026-11-15T13:58:00Z', ['in' => -1]),         // 3 invalid
            flItem($camera, null, '2026-11-15T15:00:00Z'),                       // 4 future
            flItem($camera, null, '2026-11-10T13:58:00Z'),                       // 5 older than 72 h
            'garbage',                                                           // 6
        ]], $edge)->assertOk();

        $response->assertJsonPath('data.accepted', 1);
        expect(collect($response->json('data.rejected'))->pluck('reason', 'index')->all())->toBe([
            1 => 'unknown_camera', 2 => 'unknown_area', 3 => 'invalid_payload', 4 => 'invalid_payload', 5 => 'invalid_payload', 6 => 'invalid_payload',
        ]);
        expect(flRows())->toBe(1);
    });

    it('validates the envelope and requires the device token', function () {
        [, , , $edge] = flWorld();

        $this->postJson('/api/edge/v1/flow', ['items' => []], $edge)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->postJson('/api/edge/v1/flow', [], $edge)->assertStatus(422);
        $this->postJson('/api/edge/v1/flow', ['items' => [[]]])->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');
    });

    it('stores the bucket under the organization and venue of the device', function () {
        $this->travelTo(CarbonImmutable::parse('2026-11-15T14:00:30Z'));
        [$org, $venue, $camera, $edge] = flWorld();

        $this->postJson('/api/edge/v1/flow', ['items' => [flItem($camera, null, '2026-11-15T13:58:00Z')]], $edge)->assertOk();

        $row = FlowCount::withoutGlobalScopes()->sole();
        expect($row->organization_id)->toBe($org->id)->and($row->venue_id)->toBe($venue->id)->and($row->camera_id)->toBe($camera->id);
    });
});

describe('hall-state queue', function () {
    it('is null without a queue area and without fresh data', function () {
        $this->travelTo(CarbonImmutable::parse('2026-11-15T14:00:30Z'));
        [, $venue, $camera, $edge, $owner] = flWorld();
        $this->getJson("/api/v1/venues/{$venue->id}/hall-state", $owner)->assertOk()->assertJsonPath('data.queue', null);

        $area = flArea($camera);
        $this->getJson("/api/v1/venues/{$venue->id}/hall-state", $owner)->assertOk()->assertJsonPath('data.queue', null);

        $this->postJson('/api/edge/v1/flow', ['items' => [flItem($camera, $area, '2026-11-15T13:40:00Z')]], $edge)->assertOk();
        $this->getJson("/api/v1/venues/{$venue->id}/hall-state", $owner)->assertOk()->assertJsonPath('data.queue', null);
    });

    it('estimates the wait from the queue length, free tables and the median gap between releases', function () {
        $this->travelTo(CarbonImmutable::parse('2026-11-15T14:00:30Z'));
        [, $venue, $camera, $edge, $owner] = flWorld();
        $area = flArea($camera);
        // one free table, releases 4, 6 and 10 minutes apart -> median gap 6 min
        flTable($venue);
        foreach (['13:30:00', '13:34:00', '13:40:00', '13:50:00'] as $t) {
            flEvent($venue, "2026-11-15T{$t}Z");
        }
        $this->postJson('/api/edge/v1/flow', ['items' => [flItem($camera, $area, '2026-11-15T13:59:00Z', ['queue_avg' => 2.4])]], $edge)->assertOk();

        // length = ceil(2.4) = 3; 3 / max(1, 1 free) * 6 = 18
        $this->getJson("/api/v1/venues/{$venue->id}/hall-state", $owner)->assertOk()
            ->assertJsonPath('data.queue', ['length' => 3, 'est_wait_min' => 18]);
    });

    it('uses a 5 minute gap by default and reports an empty queue as 0 minutes', function () {
        $this->travelTo(CarbonImmutable::parse('2026-11-15T14:00:30Z'));
        [, $venue, $camera, $edge, $owner] = flWorld();
        $area = flArea($camera);

        $this->postJson('/api/edge/v1/flow', ['items' => [flItem($camera, $area, '2026-11-15T13:59:00Z', ['queue_avg' => 3.0])]], $edge)->assertOk();
        // no free tables -> divisor 1; 3 * 5 = 15
        $this->getJson("/api/v1/venues/{$venue->id}/hall-state", $owner)->assertOk()->assertJsonPath('data.queue', ['length' => 3, 'est_wait_min' => 15]);

        $this->postJson('/api/edge/v1/flow', ['items' => [flItem($camera, $area, '2026-11-15T14:00:00Z', ['queue_avg' => 0])]], $edge)->assertOk();
        $this->getJson("/api/v1/venues/{$venue->id}/hall-state", $owner)->assertOk()->assertJsonPath('data.queue', ['length' => 0, 'est_wait_min' => 0]);
    });
});
