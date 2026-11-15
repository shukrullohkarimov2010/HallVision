<?php

use App\Enums\Role;
use App\Events\Broadcasting\AlertRaised;
use App\Events\Broadcasting\AlertResolved;
use App\Events\Broadcasting\HallSummaryUpdated;
use App\Events\Broadcasting\NotificationCreated;
use App\Events\Broadcasting\TableUpdated;
use App\Models\Camera;
use App\Models\EdgeDevice;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Table;
use App\Models\User;
use App\Models\Venue;
use App\Services\Edge\DeviceActivation;
use App\Services\Tables\Observation;
use App\Services\Tables\ObservationProcessor;
use App\Support\Tenant;
use App\Support\VenueDefaults;
use Carbon\CarbonImmutable;
use Illuminate\Broadcasting\Broadcasters\NullBroadcaster;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * The test environment broadcasts to a null driver, which authorizes everything. Authorization tests therefore
 * switch to the real Reverb (Pusher-protocol) driver with throw-away keys and re-register the channel rules on it.
 */
function bcUseReverb(string $host = '127.0.0.1', int $port = 1): void
{
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'hallvision-test',
        'broadcasting.connections.reverb.options.host' => $host,
        'broadcasting.connections.reverb.options.port' => $port,
        'broadcasting.connections.reverb.options.scheme' => 'http',
        'broadcasting.connections.reverb.options.useTLS' => false,
    ]);
    Broadcast::purge();
    require base_path('routes/channels.php');
}

/** @return array{0: Organization, 1: Venue} */
function bcWorld(): array
{
    $org = Organization::factory()->create(['status' => 'active']);
    $venue = Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $org->id, 'settings' => VenueDefaults::settings(), 'privacy' => VenueDefaults::privacy()]));

    return [$org, $venue];
}

function bcUser(Organization $org, Role $role, ?Venue $venue = null): array
{
    $user = User::factory()->create();
    Membership::factory()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'role' => $role, 'venue_id' => $role === Role::Owner ? null : $venue?->id]);

    return [$user, ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken]];
}

function bcAuth($test, array $headers, string $channel)
{
    return $test->postJson('/broadcasting/auth', ['socket_id' => '123.456', 'channel_name' => 'private-'.$channel], $headers);
}

describe('channel authorization (POST /broadcasting/auth)', function () {
    beforeEach(fn () => bcUseReverb());

    it('lets every role of the venue listen to the hall map channel and signs the subscription', function (Role $role) {
        [$org, $venue] = bcWorld();
        [, $h] = bcUser($org, $role, $venue);

        $res = bcAuth($this, $h, "org.{$org->id}.venue.{$venue->id}.tables")->assertOk();

        expect($res->json('auth'))->toStartWith('test-key:')->and(strlen($res->json('auth')))->toBeGreaterThan(20);
    })->with([Role::Owner, Role::Manager, Role::Host, Role::Waiter, Role::Installer]);

    it('keeps alerts for owners and managers', function (Role $role, bool $allowed) {
        [$org, $venue] = bcWorld();
        [, $h] = bcUser($org, $role, $venue);

        $res = bcAuth($this, $h, "org.{$org->id}.venue.{$venue->id}.alerts");
        $allowed ? $res->assertOk() : $res->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    })->with([
        'owner' => [Role::Owner, true], 'manager' => [Role::Manager, true],
        'host' => [Role::Host, false], 'waiter' => [Role::Waiter, false], 'installer' => [Role::Installer, false],
    ]);

    it('denies other organizations, other venues, mismatched ids and unknown venues', function () {
        [$org, $venue] = bcWorld();
        [$otherOrg, $otherVenue] = bcWorld();
        [, $foreign] = bcUser($otherOrg, Role::Owner);
        [, $owner] = bcUser($org, Role::Owner);
        $secondVenue = Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $org->id]));
        [, $secondVenueManager] = bcUser($org, Role::Manager, $secondVenue);

        // a user of another organization, for both channel kinds
        bcAuth($this, $foreign, "org.{$org->id}.venue.{$venue->id}.tables")->assertForbidden();
        bcAuth($this, $foreign, "org.{$org->id}.venue.{$venue->id}.alerts")->assertForbidden();
        // the venue of another organization cannot be reached through the own organization id, nor the other way round
        bcAuth($this, $owner, "org.{$org->id}.venue.{$otherVenue->id}.tables")->assertForbidden();
        bcAuth($this, $owner, "org.{$otherOrg->id}.venue.{$otherVenue->id}.tables")->assertForbidden();
        bcAuth($this, $owner, "org.{$otherOrg->id}.venue.{$venue->id}.tables")->assertForbidden();
        // a venue-scoped manager does not see the other venue of the same organization
        bcAuth($this, $secondVenueManager, "org.{$org->id}.venue.{$venue->id}.tables")->assertForbidden();
        bcAuth($this, $secondVenueManager, "org.{$org->id}.venue.{$secondVenue->id}.tables")->assertOk();
        // nothing there
        bcAuth($this, $owner, "org.{$org->id}.venue.999999.tables")->assertForbidden();
        bcAuth($this, $owner, 'org.999999.venue.1.tables')->assertForbidden();
    });

    it('lets a user listen only to their own personal channel', function () {
        [$org] = bcWorld();
        [$a, $ha] = bcUser($org, Role::Waiter);
        [$b] = bcUser($org, Role::Waiter);

        bcAuth($this, $ha, "user.{$a->id}")->assertOk();
        bcAuth($this, $ha, "user.{$b->id}")->assertForbidden();
    });

    it('lets a super admin into existing venues of any organization', function () {
        [$org, $venue] = bcWorld();
        $admin = User::factory()->superAdmin()->create();
        $h = ['Authorization' => 'Bearer '.$admin->createToken('t')->plainTextToken];

        bcAuth($this, $h, "org.{$org->id}.venue.{$venue->id}.tables")->assertOk();
        bcAuth($this, $h, "org.{$org->id}.venue.{$venue->id}.alerts")->assertOk();
        bcAuth($this, $h, "org.{$org->id}.venue.999999.tables")->assertForbidden();
    });

    it('requires a token and rejects unknown channels', function () {
        [$org, $venue] = bcWorld();
        [, $h] = bcUser($org, Role::Owner);

        $this->postJson('/broadcasting/auth', ['socket_id' => '1.2', 'channel_name' => "private-org.{$org->id}.venue.{$venue->id}.tables"])->assertUnauthorized();
        bcAuth($this, $h, 'something.else')->assertForbidden();
        bcAuth($this, $h, "org.{$org->id}.venue.{$venue->id}.clips")->assertForbidden();
    });

    it('does not leak the tenant context after authorization', function () {
        [$org, $venue] = bcWorld();
        [, $h] = bcUser($org, Role::Owner);

        bcAuth($this, $h, "org.{$org->id}.venue.{$venue->id}.tables")->assertOk();

        expect(Tenant::id())->toBeNull();
    });
});

describe('events', function () {
    it('has the documented channel, name and payload for every event', function () {
        $table = ['id' => 7, 'number' => 'T07', 'status' => 'seated'];
        $notification = ['id' => 'abc', 'type' => 'wait_exceeded', 'table_id' => 7];

        $cases = [
            [new TableUpdated(1, 2, $table, ['type' => 'table.seated', 'id' => 99]), 'private-org.1.venue.2.tables', 'TableUpdated', ['table' => $table, 'event' => ['type' => 'table.seated', 'id' => 99]]],
            [new TableUpdated(1, 2, $table), 'private-org.1.venue.2.tables', 'TableUpdated', ['table' => $table, 'event' => null]],
            [new HallSummaryUpdated(1, 2, ['free' => 3, 'seated' => 1], ['table_id' => 7, 'predicted_free_at' => '2026-11-15T14:00:00Z']), 'private-org.1.venue.2.tables', 'HallSummaryUpdated', ['summary' => ['free' => 3, 'seated' => 1], 'next_free' => ['table_id' => 7, 'predicted_free_at' => '2026-11-15T14:00:00Z']]],
            [new AlertRaised(1, 2, $notification), 'private-org.1.venue.2.alerts', 'AlertRaised', ['notification' => $notification]],
            [new AlertResolved(1, 2, $notification), 'private-org.1.venue.2.alerts', 'AlertResolved', ['notification' => $notification]],
            [new NotificationCreated(5, $notification), 'private-user.5', 'NotificationCreated', ['notification' => $notification]],
        ];

        foreach ($cases as [$event, $channel, $name, $payload]) {
            expect($event->broadcastOn()->name)->toBe($channel)->and($event->broadcastAs())->toBe($name)->and($event->broadcastWith())->toBe($payload)
                ->and($event->queue)->toBe('broadcasts');
        }
    });

    it('turns an observation into TableUpdated and HallSummaryUpdated on the venue channel', function () {
        Event::fake([TableUpdated::class, HallSummaryUpdated::class]);
        [$org, $venue] = bcWorld();
        $device = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]));
        $camera = Tenant::withoutScope(fn () => Camera::factory()->create(['edge_device_id' => $device->id, 'venue_id' => $venue->id, 'organization_id' => $org->id]));
        $token = $this->postJson('/api/edge/v1/activate', ['activation_code' => app(DeviceActivation::class)->issueCode($device)])->json('data.device_token');
        $table = Tenant::withoutScope(fn () => Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id, 'number' => 'T05', 'status' => 'free', 'status_since' => now()->subDay()]));
        Tenant::withoutScope(fn () => Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id, 'status' => 'free', 'status_since' => now()->subDay()]));
        $base = CarbonImmutable::now()->subSeconds(30);

        $items = array_map(fn ($t) => [
            'uuid' => (string) Str::uuid(), 'camera_id' => $camera->id, 'table_id' => $table->id, 'occurred_at' => $base->addSeconds($t)->format('Y-m-d\TH:i:s.v\Z'),
            'people_count' => 2, 'staff_count' => 0, 'tableware' => null, 'confidence' => 0.9, 'occluded' => false,
        ], [0, 10, 20]);
        $this->postJson('/api/edge/v1/observations', ['items' => $items], ['Authorization' => 'Bearer '.$token])->assertOk();

        Event::assertDispatchedTimes(TableUpdated::class, 1);
        Event::assertDispatched(TableUpdated::class, function (TableUpdated $e) use ($org, $venue, $table) {
            return $e->broadcastOn()->name === "private-org.{$org->id}.venue.{$venue->id}.tables"
                && $e->table['id'] === $table->id && $e->table['number'] === 'T05' && $e->table['status'] === 'seated'
                && $e->table['session']['guests'] === 2 && $e->table['timer']['type'] === 'wait'
                && $e->event['type'] === 'table.seated' && is_int($e->event['id']);
        });
        Event::assertDispatched(HallSummaryUpdated::class, fn (HallSummaryUpdated $e) => $e->summary['seated'] === 1 && $e->summary['free'] === 1 && $e->nextFree === null && $e->venueId === $venue->id);
    });

    it('sends nothing when the observation changed no status', function () {
        Event::fake([TableUpdated::class, HallSummaryUpdated::class]);
        [$org, $venue] = bcWorld();
        $table = Tenant::withoutScope(fn () => Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id, 'status' => 'free', 'status_since' => now()->subDay()]));

        app(ObservationProcessor::class)->processBatch($table->id, [new Observation(CarbonImmutable::now()->subSeconds(5), 0, 0, null, 0.9)]);

        Event::assertNotDispatched(TableUpdated::class);
        Event::assertNotDispatched(HallSummaryUpdated::class);
    });

    it('broadcasts manual changes made through the API', function () {
        Event::fake([TableUpdated::class]);
        [$org, $venue] = bcWorld();
        $table = Tenant::withoutScope(fn () => Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id, 'status' => 'free', 'status_since' => now()->subDay()]));
        [, $h] = bcUser($org, Role::Manager, $venue);

        $this->patchJson("/api/v1/tables/{$table->id}/status", ['status' => 'reserved'], $h + ['X-Organization-Id' => (string) $org->id])->assertOk();

        Event::assertDispatched(TableUpdated::class, fn (TableUpdated $e) => $e->table['status'] === 'reserved' && $e->event['type'] === 'table.status_manual');
    });

    it('queues the broadcast on the broadcasts queue', function () {
        Queue::fake();
        [$org, $venue] = bcWorld();
        $table = Tenant::withoutScope(fn () => Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id, 'status' => 'free', 'status_since' => now()->subDay()]));
        $base = CarbonImmutable::now()->subSeconds(30);

        app(ObservationProcessor::class)->processBatch($table->id, array_map(fn ($t) => new Observation($base->addSeconds($t), 2, 0, null, 0.9), [0, 10, 20]));

        Queue::assertPushedOn('broadcasts', BroadcastEvent::class, fn (BroadcastEvent $job) => $job->event instanceof TableUpdated);
        Queue::assertPushedOn('broadcasts', BroadcastEvent::class, fn (BroadcastEvent $job) => $job->event instanceof HallSummaryUpdated);
    });

    it('never lets a dead WebSocket server break the processing of observations', function () {
        Exceptions::fake();
        // A driver whose server is down: every broadcast throws, like Reverb with a refused connection.
        Broadcast::extend('failing', fn () => new class extends NullBroadcaster
        {
            public function broadcast(array $channels, $event, array $payload = []): void
            {
                throw new BroadcastException('connection refused');
            }
        });
        config(['broadcasting.default' => 'failing', 'broadcasting.connections.failing' => ['driver' => 'failing']]);
        Broadcast::purge();
        [$org, $venue] = bcWorld();
        $table = Tenant::withoutScope(fn () => Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id, 'status' => 'free', 'status_since' => now()->subDay()]));
        $base = CarbonImmutable::now()->subSeconds(30);

        app(ObservationProcessor::class)->processBatch($table->id, array_map(fn ($t) => new Observation($base->addSeconds($t), 2, 0, null, 0.9), [0, 10, 20]));

        expect(Table::withoutGlobalScopes()->find($table->id)->status->value)->toBe('seated');
        Exceptions::assertReported(BroadcastException::class);
    });
});
