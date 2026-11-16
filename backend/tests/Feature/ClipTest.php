<?php

use App\Enums\CommandType;
use App\Enums\EventSource;
use App\Enums\EventType;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Camera;
use App\Models\Clip;
use App\Models\ClipAccessLog;
use App\Models\EdgeCommand;
use App\Models\EdgeDevice;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Table;
use App\Models\TableEvent;
use App\Models\TableRoi;
use App\Models\User;
use App\Models\Venue;
use App\Services\Clips\ClipStorage;
use App\Services\Edge\DeviceActivation;
use App\Support\Tenant;
use App\Support\VenueDefaults;
use Carbon\CarbonImmutable;
use Database\Seeders\PlanSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(fn () => $this->seed(PlanSeeder::class));

/** @return array{0: Organization, 1: Venue, 2: EdgeDevice, 3: Camera, 4: array<string, string>, 5: array<string, string>} */
function clipWorld(array $privacy = []): array
{
    $org = Organization::factory()->create(['status' => 'active', 'plan_id' => Plan::where('code', 'pro')->value('id')]);
    $venue = Tenant::withoutScope(fn () => Venue::factory()->create([
        'organization_id' => $org->id, 'settings' => VenueDefaults::settings(), 'privacy' => $privacy + VenueDefaults::privacy(),
    ]));
    $device = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]));
    $camera = Tenant::withoutScope(fn () => Camera::factory()->create(['edge_device_id' => $device->id, 'venue_id' => $venue->id, 'organization_id' => $org->id]));
    $code = app(DeviceActivation::class)->issueCode($device);
    $token = test()->postJson('/api/edge/v1/activate', ['activation_code' => $code])->assertOk()->json('data.device_token');

    return [$org, $venue, $device, $camera, ['Authorization' => 'Bearer '.$token], clipUser($org, Role::Owner)];
}

function clipUser(Organization $org, Role $role, ?Venue $venue = null): array
{
    $user = User::factory()->create();
    Membership::factory()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'role' => $role, 'venue_id' => $role === Role::Owner ? null : $venue?->id]);

    return ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Organization-Id' => (string) $org->id];
}

function clipTable(Venue $venue, array $attrs = []): Table
{
    return Tenant::withoutScope(fn () => Table::factory()->create(array_replace(['venue_id' => $venue->id, 'organization_id' => $venue->organization_id, 'status' => 'free', 'status_since' => now()->subDay()], $attrs)));
}

function clipEvent(Venue $venue, ?Table $table = null, ?Camera $camera = null, EventType $type = EventType::TableWaitExceeded, ?CarbonImmutable $at = null): TableEvent
{
    return Tenant::withoutScope(fn () => TableEvent::create([
        'uuid' => (string) Str::uuid(), 'organization_id' => $venue->organization_id, 'venue_id' => $venue->id, 'table_id' => $table?->id, 'camera_id' => $camera?->id,
        'type' => $type, 'source' => EventSource::Ai, 'occurred_at' => $at ?? now(), 'payload' => [],
    ]));
}

function clipRow(Venue $venue, Camera $camera, ?TableEvent $event = null, array $attrs = []): Clip
{
    return Tenant::withoutScope(function () use ($venue, $camera, $event, $attrs) {
        $clip = Clip::create($attrs + [
            'organization_id' => $venue->organization_id, 'venue_id' => $venue->id, 'event_id' => $event?->id, 'camera_id' => $camera->id,
            'storage_path' => 'pending', 'duration_sec' => 20, 'size_bytes' => 1000, 'faces_blurred' => true, 'status' => 'ready', 'expires_at' => now()->addDays(30),
        ]);
        $clip->forceFill(['storage_path' => ClipStorage::path($clip, $venue->organization_id, $venue->id)])->save();
        $event?->forceFill(['clip_id' => $clip->id])->save();

        return $clip;
    });
}

function clipMp4(int $extra = 2000): string
{
    return "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom".str_repeat('v', $extra);
}

function clipMinioUp(): bool
{
    try {
        ClipStorage::disk()->exists('healthcheck-'.uniqid());

        return true;
    } catch (Throwable) {
        return false;
    }
}

function clipStore(Clip $clip, ?string $bytes = null): void
{
    ClipStorage::disk()->put($clip->storage_path, $bytes ?? clipMp4());
}

function clipFresh(Clip $c): Clip
{
    return Clip::withoutGlobalScopes()->findOrFail($c->id);
}

function clipCommands(?CommandType $type = null): array
{
    return Tenant::withoutScope(fn () => EdgeCommand::query()->when($type, fn ($q) => $q->where('type', $type->value))->orderBy('id')->get()->all());
}

describe('POST /edge/v1/clips', function () {
    it('reserves a clip for an event, links it and hands out a pre-signed PUT', function () {
        [, $venue, , $camera, $edge, $owner] = clipWorld();
        $event = clipEvent($venue, clipTable($venue), $camera);

        $res = $this->postJson('/api/edge/v1/clips', ['camera_id' => $camera->id, 'event_uuid' => $event->uuid, 'duration_sec' => 20, 'faces_blurred' => true, 'size_bytes' => 4200000], $edge)
            ->assertOk()->assertHeader('X-Server-Time')->assertJsonPath('data.status', 'pending')->assertJsonPath('data.expires_in', 900);

        $clip = clipFresh(Clip::withoutGlobalScopes()->findOrFail($res->json('data.clip_id')));
        expect($clip->event_id)->toBe($event->id)->and($clip->camera_id)->toBe($camera->id)->and($clip->venue_id)->toBe($venue->id)->and($clip->status)->toBe('pending')
            ->and($clip->duration_sec)->toBe(20)->and($clip->faces_blurred)->toBeTrue()->and($clip->size_bytes)->toBe(4200000)
            ->and($clip->storage_path)->toBe("clips/{$venue->organization_id}/{$venue->id}/{$clip->id}.mp4")
            ->and($clip->expires_at->between(now()->addDays(30)->subMinute(), now()->addDays(30)->addMinute()))->toBeTrue()
            ->and(TableEvent::withoutGlobalScopes()->find($event->id)->clip_id)->toBe($clip->id);
        expect($res->json('data.upload_url'))->toContain($clip->storage_path)->toContain('X-Amz-Signature');

        // the event feed shows the clip as pending
        $this->getJson("/api/v1/venues/{$venue->id}/events?with_clip=1", $owner)->assertOk()->assertJsonPath('data.0.clip', ['id' => $clip->id, 'status' => 'pending']);
    });

    it('takes the retention from the venue privacy settings', function () {
        [, $venue, , $camera, $edge] = clipWorld(['clip_retention_days' => 7]);
        $event = clipEvent($venue, null, $camera);

        $id = $this->postJson('/api/edge/v1/clips', ['camera_id' => $camera->id, 'event_uuid' => $event->uuid, 'duration_sec' => 20, 'faces_blurred' => true], $edge)->json('data.clip_id');

        expect(clipFresh(Clip::withoutGlobalScopes()->findOrFail($id))->expires_at->between(now()->addDays(7)->subMinute(), now()->addDays(7)->addMinute()))->toBeTrue();
    });

    it('is idempotent per event and camera', function () {
        [, $venue, , $camera, $edge] = clipWorld();
        $event = clipEvent($venue, null, $camera);
        $body = ['camera_id' => $camera->id, 'event_uuid' => $event->uuid, 'duration_sec' => 20, 'faces_blurred' => true];

        $a = $this->postJson('/api/edge/v1/clips', $body, $edge)->json('data.clip_id');
        $b = $this->postJson('/api/edge/v1/clips', $body, $edge)->assertOk()->json('data.clip_id');

        expect($b)->toBe($a)->and(Clip::withoutGlobalScopes()->count())->toBe(1);

        Clip::withoutGlobalScopes()->whereKey($a)->update(['status' => 'ready']);
        $this->postJson('/api/edge/v1/clips', $body, $edge)->assertOk()->assertJsonPath('data.status', 'ready')->assertJsonPath('data.upload_url', null);
    });

    it('answers 403 when the venue has clips switched off', function () {
        [, $venue, , $camera, $edge] = clipWorld(['clips_enabled' => false]);
        $event = clipEvent($venue, null, $camera);

        $this->postJson('/api/edge/v1/clips', ['camera_id' => $camera->id, 'event_uuid' => $event->uuid, 'duration_sec' => 20, 'faces_blurred' => true], $edge)
            ->assertForbidden()->assertJsonPath('error.code', 'forbidden')->assertJsonPath('error.details.reason', 'clips_disabled');
        expect(Clip::withoutGlobalScopes()->count())->toBe(0)->and(TableEvent::withoutGlobalScopes()->find($event->id)->clip_id)->toBeNull();
    });

    it('answers 403 when the plan has no clips', function () {
        [$org, $venue, , $camera, $edge] = clipWorld();
        $org->update(['plan_id' => Plan::factory()->create(['limits' => ['clips' => false] + Plan::where('code', 'pro')->first()->limits])->id]);
        $event = clipEvent($venue, null, $camera);

        $this->postJson('/api/edge/v1/clips', ['camera_id' => $camera->id, 'event_uuid' => $event->uuid, 'duration_sec' => 20, 'faces_blurred' => true], $edge)->assertForbidden();
    });

    it('validates the body and the ownership', function () {
        [$org, $venue, , $camera, $edge] = clipWorld();
        $event = clipEvent($venue, null, $camera);
        [, $otherVenue, , $otherCamera] = clipWorld();
        $ok = ['camera_id' => $camera->id, 'event_uuid' => $event->uuid, 'duration_sec' => 20, 'faces_blurred' => true];

        foreach ([['duration_sec' => 0], ['duration_sec' => 121], ['event_uuid' => 'nope'], ['faces_blurred' => null], ['size_bytes' => 0], ['size_bytes' => 999999999999]] as $bad) {
            $this->postJson('/api/edge/v1/clips', $bad + $ok, $edge)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        }
        $this->postJson('/api/edge/v1/clips', ['event_uuid' => (string) Str::uuid()] + $ok, $edge)->assertStatus(422)->assertJsonValidationErrorFor('event_uuid', 'error.details');
        $this->postJson('/api/edge/v1/clips', ['event_uuid' => clipEvent($otherVenue)->uuid] + $ok, $edge)->assertStatus(422); // an event of another venue
        $this->postJson('/api/edge/v1/clips', ['camera_id' => $otherCamera->id] + $ok, $edge)->assertNotFound();
        $this->postJson('/api/edge/v1/clips', $ok)->assertUnauthorized();
    });
});

describe('POST /edge/v1/clips/{id}/complete', function () {
    it('refuses while nothing has been uploaded and for other devices', function () {
        [, $venue, , $camera, $edge] = clipWorld();
        $clip = clipRow($venue, $camera, null, ['status' => 'pending']);
        [, , , , $strangerEdge] = clipWorld();

        $this->postJson("/api/edge/v1/clips/{$clip->id}/complete", [], $edge)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->postJson("/api/edge/v1/clips/{$clip->id}/complete", [], $strangerEdge)->assertNotFound();
        $this->postJson('/api/edge/v1/clips/999999/complete', [], $edge)->assertNotFound();
        expect(clipFresh($clip)->status)->toBe('pending');
    })->skip(fn () => ! clipMinioUp(), 'MinIO / S3 is not reachable.');

    it('uploads through the pre-signed URL, completes and plays back through the dashboard link', function () {
        [, $venue, , $camera, $edge, $owner] = clipWorld();
        $event = clipEvent($venue, clipTable($venue), $camera);
        $bytes = clipMp4(5000);

        $target = $this->postJson('/api/edge/v1/clips', ['camera_id' => $camera->id, 'event_uuid' => $event->uuid, 'duration_sec' => 20, 'faces_blurred' => true], $edge)->assertOk()->json('data');
        Http::withHeaders((array) $target['headers'])->withBody($bytes, 'video/mp4')->put($target['upload_url'])->throw();
        $this->postJson("/api/edge/v1/clips/{$target['clip_id']}/complete", [], $edge)->assertOk()->assertJsonPath('data.status', 'ready')->assertJsonPath('data.size_bytes', strlen($bytes));
        $this->postJson("/api/edge/v1/clips/{$target['clip_id']}/complete", [], $edge)->assertOk(); // retry is harmless

        $this->getJson("/api/v1/venues/{$venue->id}/events?with_clip=1", $owner)->assertJsonPath('data.0.clip', ['id' => $target['clip_id'], 'status' => 'ready']);
        $url = $this->getJson("/api/v1/clips/{$target['clip_id']}", $owner)->assertOk()->json('data.url');
        expect(Http::get($url)->body())->toBe($bytes);

        ClipStorage::disk()->delete(clipFresh(Clip::withoutGlobalScopes()->findOrFail($target['clip_id']))->storage_path);
    })->skip(fn () => ! clipMinioUp(), 'MinIO / S3 is not reachable.');

    it('rejects a file that is not an MP4 or is too big, and removes it', function () {
        [, $venue, , $camera, $edge] = clipWorld();
        $notMp4 = clipRow($venue, $camera, null, ['status' => 'pending']);
        $big = clipRow($venue, $camera, null, ['status' => 'pending']);
        clipStore($notMp4, 'GIF89a this is not a video at all');
        clipStore($big, clipMp4(5000));
        config(['hallvision.clip_max_bytes' => 1000]);

        $this->postJson("/api/edge/v1/clips/{$notMp4->id}/complete", [], $edge)->assertStatus(422);
        $this->postJson("/api/edge/v1/clips/{$big->id}/complete", [], $edge)->assertStatus(422);

        expect(ClipStorage::disk()->exists($notMp4->storage_path))->toBeFalse()->and(ClipStorage::disk()->exists($big->storage_path))->toBeFalse()
            ->and(clipFresh($notMp4)->status)->toBe('pending')->and(clipFresh($big)->status)->toBe('pending');
    })->skip(fn () => ! clipMinioUp(), 'MinIO / S3 is not reachable.');
});

describe('GET /clips/{id}', function () {
    it('gives a 5-minute pre-signed link and writes clip_access_logs and the audit log', function () {
        [$org, $venue, , $camera, , $owner] = clipWorld();
        $event = clipEvent($venue, clipTable($venue), $camera);
        $clip = clipRow($venue, $camera, $event);
        $user = User::query()->whereHas('memberships', fn ($q) => $q->where('organization_id', $org->id))->firstOrFail();

        $res = $this->getJson("/api/v1/clips/{$clip->id}", $owner + ['User-Agent' => 'HallVisionTest/1.0'])->assertOk()->assertJsonPath('data.expires_in', 300);

        parse_str((string) parse_url($res->json('data.url'), PHP_URL_QUERY), $q);
        // the SDK subtracts its own time() from the expiry: a second may tick in between
        expect((int) $q['X-Amz-Expires'])->toBeBetween(299, 300)->and($res->json('data.url'))->toContain($clip->storage_path);
        $log = ClipAccessLog::query()->where('clip_id', $clip->id)->get();
        expect($log)->toHaveCount(1)->and($log[0]->user_id)->toBe($user->id)->and($log[0]->ip)->toBe('127.0.0.1')->and($log[0]->user_agent)->toBe('HallVisionTest/1.0')
            ->and($log[0]->accessed_at->diffInSeconds(now(), true))->toBeLessThan(5);
        expect(AuditLog::withoutGlobalScopes()->where('action', 'clip.accessed')->where('organization_id', $org->id)->count())->toBe(1);

        $this->getJson("/api/v1/clips/{$clip->id}", $owner)->assertOk();
        expect(ClipAccessLog::query()->where('clip_id', $clip->id)->count())->toBe(2);
    });

    it('answers 403 when the venue switched clips off, 409 while the clip is not ready, and logs nothing', function () {
        [, $venue, , $camera, , $owner] = clipWorld();
        $pending = clipRow($venue, $camera, null, ['status' => 'pending']);
        $ready = clipRow($venue, $camera);

        $this->getJson("/api/v1/clips/{$pending->id}", $owner)->assertStatus(409)->assertJsonPath('error.code', 'conflict');

        $this->patchJson("/api/v1/venues/{$venue->id}/privacy", ['clips_enabled' => false], $owner)->assertOk();
        $this->getJson("/api/v1/clips/{$ready->id}", $owner)->assertForbidden()->assertJsonPath('error.details.reason', 'clips_disabled');
        expect(ClipAccessLog::query()->count())->toBe(0);
    });

    it('is limited to owner and manager, and hidden from other organizations', function (Role $role, bool $allowed) {
        [$org, $venue, , $camera] = clipWorld();
        $clip = clipRow($venue, $camera);
        $h = clipUser($org, $role, $venue);

        $res = $this->getJson("/api/v1/clips/{$clip->id}", $h);
        $allowed ? $res->assertOk() : $res->assertForbidden();
        $list = $this->getJson("/api/v1/venues/{$venue->id}/clips", $h);
        $allowed ? $list->assertOk() : $list->assertForbidden();
    })->with([
        'owner' => [Role::Owner, true], 'manager' => [Role::Manager, true],
        'host' => [Role::Host, false], 'waiter' => [Role::Waiter, false], 'installer' => [Role::Installer, false],
    ]);

    it('answers 402 on a plan without the clips feature', function () {
        [$org, $venue, , $camera, , $owner] = clipWorld();
        $clip = clipRow($venue, $camera);
        $org->update(['plan_id' => Plan::factory()->create(['limits' => ['clips' => false] + Plan::where('code', 'pro')->first()->limits])->id]);

        $this->getJson("/api/v1/clips/{$clip->id}", $owner)->assertStatus(402)->assertJsonPath('error.details.feature', 'clips');
        $this->getJson("/api/v1/venues/{$venue->id}/clips", $owner)->assertStatus(402);
    });
});

describe('GET /venues/{id}/clips', function () {
    it('lists clips of the venue with event info, filters and pagination, newest first', function () {
        [, $venue, , $camera, , $owner] = clipWorld();
        [$a, $b] = [clipTable($venue, ['number' => 'A']), clipTable($venue, ['number' => 'B'])];
        $c1 = clipRow($venue, $camera, clipEvent($venue, $a, $camera), ['created_at' => '2026-11-10 10:00:00']);
        $c2 = clipRow($venue, $camera, clipEvent($venue, $b, $camera), ['created_at' => '2026-11-12 10:00:00', 'status' => 'pending']);
        $c3 = clipRow($venue, $camera, clipEvent($venue, $a, $camera), ['created_at' => '2026-11-14 10:00:00']);
        [, $otherVenue, , $otherCamera] = clipWorld();
        clipRow($otherVenue, $otherCamera);
        $ids = fn (string $qs) => collect($this->getJson("/api/v1/venues/{$venue->id}/clips$qs", $owner)->assertOk()->json('data'))->pluck('id')->all();

        expect($ids(''))->toBe([$c3->id, $c2->id, $c1->id])
            ->and($ids('?status=ready'))->toBe([$c3->id, $c1->id])->and($ids('?table_id='.$b->id))->toBe([$c2->id])
            ->and($ids('?from=2026-11-11&to=2026-11-13'))->toBe([$c2->id]);

        $row = $this->getJson("/api/v1/venues/{$venue->id}/clips?per_page=1&page=2", $owner)->assertOk()->assertJsonPath('meta.total', 3)->json('data.0');
        expect($row['id'])->toBe($c2->id)->and($row['event']['table_number'])->toBe('B')->and($row['event']['type'])->toBe('table.wait_exceeded')
            ->and($row)->toMatchArray(['duration_sec' => 20, 'faces_blurred' => true, 'status' => 'pending', 'camera_id' => $camera->id])
            ->and($row)->not->toHaveKey('storage_path');
        $this->getJson("/api/v1/venues/{$venue->id}/clips?status=weird", $owner)->assertStatus(422);
    });
});

describe('DELETE /clips/{id}', function () {
    it('removes the file, hides the clip and detaches it from the event', function () {
        [$org, $venue, , $camera, , $owner] = clipWorld();
        $event = clipEvent($venue, clipTable($venue), $camera);
        $clip = clipRow($venue, $camera, $event);
        clipStore($clip);

        $this->deleteJson("/api/v1/clips/{$clip->id}", [], $owner)->assertNoContent();

        expect(ClipStorage::disk()->exists($clip->storage_path))->toBeFalse()
            ->and(clipFresh($clip)->deleted_at)->not->toBeNull()
            ->and(TableEvent::withoutGlobalScopes()->find($event->id)->clip_id)->toBeNull()
            ->and(AuditLog::withoutGlobalScopes()->where('action', 'clip.deleted')->where('organization_id', $org->id)->count())->toBe(1);
        $this->getJson("/api/v1/clips/{$clip->id}", $owner)->assertNotFound();
        $this->deleteJson("/api/v1/clips/{$clip->id}", [], $owner)->assertNotFound();
        $this->getJson("/api/v1/venues/{$venue->id}/clips", $owner)->assertJsonPath('meta.total', 0);
        $this->getJson("/api/v1/venues/{$venue->id}/events", $owner)->assertJsonPath('data.0.clip', null);
    })->skip(fn () => ! clipMinioUp(), 'MinIO / S3 is not reachable.');

    it('is forbidden for hosts and waiters', function (Role $role) {
        [$org, $venue, , $camera] = clipWorld();
        $clip = clipRow($venue, $camera);

        $this->deleteJson("/api/v1/clips/{$clip->id}", [], clipUser($org, $role, $venue))->assertForbidden();
        expect(clipFresh($clip)->deleted_at)->toBeNull();
    })->with([Role::Host, Role::Waiter, Role::Installer]);
});

describe('clips:purge', function () {
    it('deletes expired clips from storage and keeps live ones (retention)', function () {
        [, $venue, , $camera] = clipWorld();
        $expired = clipRow($venue, $camera, clipEvent($venue), ['expires_at' => now()->subMinute()]);
        $live = clipRow($venue, $camera, null, ['expires_at' => now()->addDays(5)]);
        clipStore($expired);
        clipStore($live);

        Artisan::call('clips:purge');

        expect(clipFresh($expired)->deleted_at)->not->toBeNull()->and(ClipStorage::disk()->exists($expired->storage_path))->toBeFalse()
            ->and(TableEvent::withoutGlobalScopes()->where('clip_id', $expired->id)->count())->toBe(0)
            ->and(clipFresh($live)->deleted_at)->toBeNull()->and(ClipStorage::disk()->exists($live->storage_path))->toBeTrue()
            ->and(AuditLog::withoutGlobalScopes()->where('action', 'clip.purged')->count())->toBe(1);
        ClipStorage::disk()->delete($live->storage_path);

        Artisan::call('clips:purge'); // nothing more to do
        expect(AuditLog::withoutGlobalScopes()->where('action', 'clip.purged')->count())->toBe(1);
    })->skip(fn () => ! clipMinioUp(), 'MinIO / S3 is not reachable.');

    it('applies a retention that was shortened after the clip was recorded', function () {
        [, $venue, , $camera, , $owner] = clipWorld(['clip_retention_days' => 30]);
        $old = clipRow($venue, $camera, null, ['created_at' => now()->subDays(10), 'expires_at' => now()->addDays(20)]);
        $recent = clipRow($venue, $camera, null, ['created_at' => now()->subDays(2), 'expires_at' => now()->addDays(28)]);
        clipStore($old);
        clipStore($recent);

        Artisan::call('clips:purge');
        expect(clipFresh($old)->deleted_at)->toBeNull();

        $this->patchJson("/api/v1/venues/{$venue->id}/privacy", ['clip_retention_days' => 7], $owner)->assertOk();
        Artisan::call('clips:purge');

        expect(clipFresh($old)->deleted_at)->not->toBeNull()->and(ClipStorage::disk()->exists($old->storage_path))->toBeFalse()
            ->and(clipFresh($recent)->deleted_at)->toBeNull();
        ClipStorage::disk()->delete($recent->storage_path);
    })->skip(fn () => ! clipMinioUp(), 'MinIO / S3 is not reachable.');

    it('cleans up uploads that never finished', function () {
        [, $venue, , $camera] = clipWorld();
        $stuck = clipRow($venue, $camera, null, ['status' => 'pending', 'created_at' => now()->subHours(7)]);
        $fresh = clipRow($venue, $camera, null, ['status' => 'pending', 'created_at' => now()->subHours(1)]);
        $failedOld = clipRow($venue, $camera, null, ['status' => 'failed', 'created_at' => now()->subDays(2)]);
        $failedNew = clipRow($venue, $camera, null, ['status' => 'failed', 'created_at' => now()->subHours(2)]);

        Artisan::call('clips:purge');

        expect(clipFresh($stuck)->deleted_at)->not->toBeNull()->and(clipFresh($failedOld)->deleted_at)->not->toBeNull()
            ->and(clipFresh($fresh)->deleted_at)->toBeNull()->and(clipFresh($failedNew)->deleted_at)->toBeNull();
    })->skip(fn () => ! clipMinioUp(), 'MinIO / S3 is not reachable.');

    it('keeps the row when the storage fails, so the next run retries', function () {
        [, $venue, , $camera] = clipWorld();
        $clip = clipRow($venue, $camera, null, ['expires_at' => now()->subMinute()]);
        config(['hallvision.media_disk' => 'broken', 'filesystems.disks.broken' => [
            'driver' => 's3', 'key' => 'x', 'secret' => 'x', 'region' => 'us-east-1', 'bucket' => 'b', 'endpoint' => 'http://127.0.0.1:1', 'use_path_style_endpoint' => true, 'throw' => true,
        ]]);

        $code = Artisan::call('clips:purge');

        expect($code)->toBe(1)->and(clipFresh($clip)->deleted_at)->toBeNull();
    });
});

describe('capture_clip command', function () {
    /** Seats a table at t=0 and sends the observation that crosses the 300 s wait threshold at t=300. */
    function clipWaitScenario($test, Venue $venue, Camera $camera, array $edge, CarbonImmutable $base, int $lag = 1): Table
    {
        $table = clipTable($venue);
        Tenant::withoutScope(fn () => TableRoi::create(['organization_id' => $venue->organization_id, 'camera_id' => $camera->id, 'table_id' => $table->id, 'polygon' => [[0.1, 0.1], [0.4, 0.1], [0.4, 0.4]]]));
        $test->travelTo($base->addSeconds(300 + $lag));
        $items = array_map(fn ($t) => [
            'uuid' => (string) Str::uuid(), 'camera_id' => $camera->id, 'table_id' => $table->id, 'occurred_at' => $base->addSeconds($t)->format('Y-m-d\TH:i:s.v\Z'),
            'people_count' => 2, 'staff_count' => 0, 'tableware' => null, 'confidence' => 0.9, 'occluded' => false,
        ], [0, 10, 20, 280, 290, 300]);
        $test->postJson('/api/edge/v1/observations', ['items' => $items], $edge)->assertOk();

        return $table;
    }

    it('asks the camera for a clip when a live wait crosses the threshold', function () {
        [, $venue, $device, $camera, $edge] = clipWorld();
        $base = CarbonImmutable::parse('2026-11-15T14:00:00Z');

        $table = clipWaitScenario($this, $venue, $camera, $edge, $base);

        expect(Table::withoutGlobalScopes()->find($table->id)->status->value)->toBe('waiting');
        $commands = clipCommands(CommandType::CaptureClip);
        expect($commands)->toHaveCount(1)->and($commands[0]->edge_device_id)->toBe($device->id)->and($commands[0]->status)->toBe('pending');
        $event = TableEvent::withoutGlobalScopes()->where('type', 'table.wait_exceeded')->firstOrFail();
        expect($commands[0]->payload)->toEqual([
            'camera_id' => $camera->id, 'event_uuid' => $event->uuid, 'occurred_at' => '2026-11-15T14:05:00.000Z', 'pre_sec' => 10, 'post_sec' => 10,
        ]);

        // the agent picks it up with its next poll
        $this->getJson('/api/edge/v1/commands', $edge)->assertJsonPath('data.0.type', 'capture_clip')->assertJsonPath('data.0.payload.event_uuid', $event->uuid);
        $this->travelBack();
    });

    it('does nothing when clips are off, when the plan has no clips, or for replayed history', function () {
        $base = CarbonImmutable::parse('2026-11-15T14:00:00Z');

        [, $venue, , $camera, $edge] = clipWorld(['clips_enabled' => false]);
        clipWaitScenario($this, $venue, $camera, $edge, $base);
        expect(clipCommands(CommandType::CaptureClip))->toBe([]);

        [$org, $venue2, , $camera2, $edge2] = clipWorld();
        $org->update(['plan_id' => Plan::factory()->create(['limits' => ['clips' => false] + Plan::where('code', 'pro')->first()->limits])->id]);
        clipWaitScenario($this, $venue2, $camera2, $edge2, $base);
        expect(clipCommands(CommandType::CaptureClip))->toBe([]);

        [, $venue3, , $camera3, $edge3] = clipWorld();
        clipWaitScenario($this, $venue3, $camera3, $edge3, $base, lag: 3600); // an hour old: history
        expect(clipCommands(CommandType::CaptureClip))->toBe([])
            ->and(TableEvent::withoutGlobalScopes()->where('type', 'table.wait_exceeded')->count())->toBe(3);
        $this->travelBack();
    });

    it('does not queue the same capture twice', function () {
        [, $venue, , $camera, $edge] = clipWorld();
        $base = CarbonImmutable::parse('2026-11-15T14:00:00Z');
        $table = clipWaitScenario($this, $venue, $camera, $edge, $base);

        $this->travelTo($base->addSeconds(320));
        Artisan::call('tables:tick');

        expect(clipCommands(CommandType::CaptureClip))->toHaveCount(1)->and(Table::withoutGlobalScopes()->find($table->id)->status->value)->toBe('waiting');
        $this->travelBack();
    });

    it('marks the reserved clip failed when the agent reports a failure', function () {
        [, $venue, , $camera, $edge] = clipWorld();
        $base = CarbonImmutable::parse('2026-11-15T14:00:00Z');
        clipWaitScenario($this, $venue, $camera, $edge, $base);
        $event = TableEvent::withoutGlobalScopes()->where('type', 'table.wait_exceeded')->firstOrFail();
        $commandId = clipCommands(CommandType::CaptureClip)[0]->id;
        $this->postJson('/api/edge/v1/clips', ['camera_id' => $camera->id, 'event_uuid' => $event->uuid, 'duration_sec' => 20, 'faces_blurred' => true], $edge)->assertOk();

        $this->postJson("/api/edge/v1/commands/$commandId/result", ['status' => 'failed', 'result' => ['error' => 'ring buffer is empty']], $edge)->assertOk();

        expect(Clip::withoutGlobalScopes()->where('event_id', $event->id)->value('status'))->toBe('failed');
        $this->travelBack();
    });
});
