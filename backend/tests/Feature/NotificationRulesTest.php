<?php

use App\Enums\AckAction;
use App\Enums\CameraStatus;
use App\Enums\NotificationStatus;
use App\Enums\Role;
use App\Enums\RuleType;
use App\Events\Broadcasting\AlertRaised;
use App\Events\Broadcasting\AlertResolved;
use App\Events\Broadcasting\NotificationCreated;
use App\Models\AuditLog;
use App\Models\Camera;
use App\Models\EdgeDevice;
use App\Models\Membership;
use App\Models\Notification;
use App\Models\NotificationRule;
use App\Models\Organization;
use App\Models\PushToken;
use App\Models\Shift;
use App\Models\StaffAssignment;
use App\Models\Table;
use App\Models\User;
use App\Models\Venue;
use App\Models\Zone;
use App\Services\Edge\DeviceHealth;
use App\Services\Notifications\Channels\ChannelResult;
use App\Services\Notifications\Channels\FcmChannel;
use App\Services\Notifications\Channels\WebPushChannel;
use App\Services\Notifications\NotificationSender;
use App\Services\Notifications\RuleEngine;
use App\Services\Tables\Observation;
use App\Services\Tables\ObservationProcessor;
use App\Services\Venues\VenueProvisioner;
use App\Support\Tenant;
use App\Support\VenueDefaults;
use App\Support\WorkingHours;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Tests\Support\FakeChannel;

const NR_BASE = '2026-11-15T14:00:00Z';

beforeEach(function () {
    // Pushes go to fakes; the real channels are tested at the end of the file.
    $this->fcm = new FakeChannel;
    $this->webpush = new FakeChannel;
    $this->app->instance('notifications.channel.fcm', $this->fcm);
    $this->app->instance('notifications.channel.webpush', $this->webpush);
    Event::fake([AlertRaised::class, AlertResolved::class, NotificationCreated::class]);
});

/** @return array{0: Organization, 1: Venue} venue with the default rules and no opening hours (always open) */
function nrWorld(array $venueAttrs = []): array
{
    $org = Organization::factory()->create(['status' => 'active']);
    $venue = Tenant::withoutScope(fn () => Venue::factory()->create($venueAttrs + [
        'organization_id' => $org->id, 'timezone' => 'Asia/Almaty', 'working_hours' => [],
        'settings' => VenueDefaults::settings(), 'privacy' => VenueDefaults::privacy(),
    ]));
    Tenant::withoutScope(fn () => app(VenueProvisioner::class)->createDefaultRules($venue));

    return [$org, $venue];
}

function nrUser(Organization $org, Role $role, ?Venue $venue = null, ?string $token = null, string $platform = 'ios', string $locale = 'ru'): User
{
    $user = User::factory()->create(['locale' => $locale]);
    Membership::factory()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'role' => $role, 'venue_id' => $role === Role::Owner ? null : $venue?->id]);
    if ($token !== null) {
        PushToken::create(['user_id' => $user->id, 'platform' => $platform, 'token' => $token, 'subscription' => $platform === 'web' ? ['endpoint' => 'https://push.example/'.$token, 'keys' => ['p256dh' => 'x', 'auth' => 'y']] : null]);
    }

    return $user;
}

function nrHeaders(User $user, Organization $org): array
{
    return ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Organization-Id' => (string) $org->id];
}

function nrShift(User $user, Venue $venue, ?Table $table = null, ?Zone $zone = null): void
{
    Tenant::withoutScope(function () use ($user, $venue, $table, $zone) {
        $shift = Shift::create(['organization_id' => $venue->organization_id, 'venue_id' => $venue->id, 'user_id' => $user->id, 'started_at' => now()->subHour()]);
        if ($table || $zone) {
            StaffAssignment::create(['organization_id' => $venue->organization_id, 'shift_id' => $shift->id, 'user_id' => $user->id, 'table_id' => $table?->id, 'zone_id' => $zone?->id]);
        }
    });
}

function nrTable(Venue $venue, array $attrs = []): Table
{
    return Tenant::withoutScope(fn () => Table::factory()->create(array_replace(['venue_id' => $venue->id, 'organization_id' => $venue->organization_id, 'status' => 'free', 'status_since' => now()->subDay()], $attrs)));
}

/** Seats guests at base and lets the 300 s wait run out at base+300 (live, processed at base+300). */
function nrWait(Table $table, CarbonImmutable $base): void
{
    test()->travelTo($base->addSeconds(300));
    app(ObservationProcessor::class)->processBatch($table->id, array_map(fn ($t) => new Observation($base->addSeconds($t), 2, 0, null, 0.9), [0, 10, 20, 280, 290, 300]));
}

function nrRows(?array $where = null): Collection
{
    return Tenant::withoutScope(fn () => Notification::query()->when($where, fn ($q) => $q->where($where))->orderBy('created_at')->orderBy('repeat_no')->get());
}

function nrTick(CarbonImmutable $at): void
{
    test()->travelTo($at);
    app(RuleEngine::class)->tick(CarbonImmutable::now());
}

describe('the waiting-table scenario (acceptance)', function () {
    it('pushes, repeats every 180 s, escalates at 600 s and closes when service starts', function () {
        $base = CarbonImmutable::parse(NR_BASE);
        $this->travelTo($base);
        [$org, $venue] = nrWorld();
        $table = nrTable($venue, ['number' => 'T02']);
        $waiter = nrUser($org, Role::Waiter, $venue, 'waiter-phone');
        $manager = nrUser($org, Role::Manager, $venue, 'manager-phone');
        nrShift($waiter, $venue, $table);

        // 1. guests wait 300 s -> one push to the assigned waiter, the hall screen gets AlertRaised
        nrWait($table, $base);
        expect($this->fcm->titles())->toBe(['Стол T02: нужен официант'])
            ->and($this->fcm->sent[0]['user'])->toBe($waiter->id)->and($this->fcm->sent[0]['tokens'])->toBe(['waiter-phone'])
            ->and($this->fcm->sent[0]['body'])->toBe('Гости ждут 5 мин. Зона: без зоны');
        $first = nrRows()->first();
        expect($first->status)->toBe(NotificationStatus::Sent)->and($first->channel->value)->toBe('fcm')->and($first->repeat_no)->toBe(0)
            ->and($first->data)->toMatchArray(['kind' => 'alert', 'table_id' => $table->id, 'table_number' => 'T02', 'venue_id' => $venue->id, 'type' => 'wait_exceeded', 'deep_link' => "/waiter/tables/{$table->id}"])
            ->and($first->event_id)->not->toBeNull()->and($first->rule_id)->not->toBeNull()->and($first->sent_at)->not->toBeNull();
        Event::assertDispatched(AlertRaised::class, fn (AlertRaised $e) => $e->venueId === $venue->id && $e->notification['type'] === 'wait_exceeded' && $e->broadcastOn()->name === "private-org.{$org->id}.venue.{$venue->id}.alerts");
        Event::assertDispatched(NotificationCreated::class, fn (NotificationCreated $e) => $e->userId === $waiter->id);

        // 2. repeats every 180 s, at most 3
        nrTick($base->addSeconds(479));
        expect($this->fcm->sent)->toHaveCount(1);
        nrTick($base->addSeconds(480));
        expect($this->fcm->titles())->toBe(['Стол T02: нужен официант', 'Стол T02: всё ещё ждут'])
            ->and($this->fcm->sent[1]['body'])->toBe('Уже 8 мин без обслуживания');
        nrTick($base->addSeconds(660));
        nrTick($base->addSeconds(840));
        nrTick($base->addSeconds(1020)); // max_repeats reached
        $waiterRows = nrRows(['user_id' => $waiter->id]);
        expect($waiterRows->pluck('repeat_no')->all())->toBe([0, 1, 2, 3])->and($waiterRows->pluck('data.alert_id')->unique())->toHaveCount(1);

        // 3. escalation to the manager 600 s after the first push (base+900), once
        $managerRows = nrRows(['user_id' => $manager->id]);
        expect($managerRows)->toHaveCount(1)->and($managerRows[0]->title)->toBe('Эскалация: стол T02')->and($managerRows[0]->data['kind'])->toBe('escalation');  // the first tick after +900 s is at +1020 s
        expect(CarbonImmutable::instance($managerRows[0]->created_at)->gte($base->addSeconds(900)))->toBeTrue();

        // 4. the waiter starts the service -> everything is resolved, AlertResolved, no more pushes
        $this->travelTo($base->addSeconds(1100));
        $this->postJson("/api/v1/tables/{$table->id}/service-started", [], nrHeaders($waiter, $org))->assertOk()->assertJsonPath('data.status', 'serving');
        expect(nrRows()->every(fn (Notification $n) => isset($n->data['resolved_at'])))->toBeTrue();
        Event::assertDispatched(AlertResolved::class, fn (AlertResolved $e) => $e->notification['type'] === 'wait_exceeded');

        $sent = count($this->fcm->sent);
        nrTick($base->addSeconds(2000));
        expect($this->fcm->sent)->toHaveCount($sent);
        $this->travelBack();
    });

    it('escalates exactly at 600 s', function () {
        $base = CarbonImmutable::parse(NR_BASE);
        [$org, $venue] = nrWorld();
        $table = nrTable($venue);
        $waiter = nrUser($org, Role::Waiter, $venue, 'w');
        $manager = nrUser($org, Role::Manager, $venue, 'm');
        nrShift($waiter, $venue, $table);
        nrWait($table, $base);

        nrTick($base->addSeconds(899));
        expect(nrRows(['user_id' => $manager->id]))->toHaveCount(0);
        nrTick($base->addSeconds(900));
        expect(nrRows(['user_id' => $manager->id]))->toHaveCount(1);
        nrTick($base->addSeconds(1500));
        expect(nrRows(['user_id' => $manager->id]))->toHaveCount(1);
        $this->travelBack();
    });

    it('stops repeats and escalation when someone accepted, pauses them for 120 s on "on my way"', function () {
        $base = CarbonImmutable::parse(NR_BASE);
        [$org, $venue] = nrWorld();
        $table = nrTable($venue);
        $waiter = nrUser($org, Role::Waiter, $venue, 'w');
        $manager = nrUser($org, Role::Manager, $venue, 'm');
        nrShift($waiter, $venue, $table);
        nrWait($table, $base);

        // on my way at +100: the repeat due at +180 waits until +220
        nrRows()->first()->forceFill(['ack_action' => AckAction::OnMyWay, 'acknowledged_at' => $base->addSeconds(400)])->save();
        nrTick($base->addSeconds(480));
        expect(nrRows(['user_id' => $waiter->id]))->toHaveCount(1);
        nrTick($base->addSeconds(521));
        expect(nrRows(['user_id' => $waiter->id]))->toHaveCount(2);

        // accepted: nothing more, no escalation either
        nrRows()->last()->forceFill(['ack_action' => AckAction::Accepted, 'acknowledged_at' => $base->addSeconds(530)])->save();
        nrTick($base->addSeconds(2000));
        expect(nrRows(['user_id' => $waiter->id]))->toHaveCount(2)->and(nrRows(['user_id' => $manager->id]))->toHaveCount(0);
        $this->travelBack();
    });

    it('keeps one active alert per table and type', function () {
        $base = CarbonImmutable::parse(NR_BASE);
        [$org, $venue] = nrWorld();
        $table = nrTable($venue);
        $waiter = nrUser($org, Role::Waiter, $venue, 'w');
        nrShift($waiter, $venue, $table);
        nrWait($table, $base);

        $engine = app(RuleEngine::class);
        $created = $engine->raise($venue, RuleType::WaitExceeded, Table::withoutGlobalScopes()->find($table->id), [], null, true, CarbonImmutable::now());

        expect($created)->toBe(0)->and(nrRows())->toHaveCount(1);
        $this->travelBack();
    });

    it('sends the alert to the managers when nobody is on shift (chain step e)', function () {
        $base = CarbonImmutable::parse(NR_BASE);
        [$org, $venue] = nrWorld();
        $table = nrTable($venue);
        nrUser($org, Role::Waiter, $venue, 'idle-waiter'); // exists, but no shift
        $manager = nrUser($org, Role::Manager, $venue, 'm');

        nrWait($table, $base);

        expect(nrRows()->pluck('user_id')->all())->toBe([$manager->id])->and($this->fcm->sent[0]['tokens'])->toBe(['m']);
        $this->travelBack();
    });
});

describe('suppression (docs/06 section 4.2 step 8)', function () {
    it('records replayed history as suppressed and pushes nothing', function () {
        $base = CarbonImmutable::parse(NR_BASE);
        [$org, $venue] = nrWorld();
        $table = nrTable($venue);
        $waiter = nrUser($org, Role::Waiter, $venue, 'w');
        nrShift($waiter, $venue, $table);

        $this->travelTo($base->addHour()); // the same story, an hour later: offline buffer replay
        app(ObservationProcessor::class)->processBatch($table->id, array_map(fn ($t) => new Observation($base->addSeconds($t), 2, 0, null, 0.9), [0, 10, 20, 280, 290, 300]));

        expect(nrRows()->pluck('status')->all())->toBe([NotificationStatus::Suppressed])->and(nrRows()->first()->error)->toBe('replay')->and($this->fcm->sent)->toBe([]);
        Event::assertNotDispatched(AlertRaised::class);
        $this->travelBack();
    });

    it('C29: a wait outside opening hours is suppressed', function () {
        $base = CarbonImmutable::parse('2026-11-15T20:00:00Z'); // 01:00 in Almaty
        [$org, $venue] = nrWorld(['working_hours' => VenueDefaults::workingHours()]);
        $table = nrTable($venue);
        $waiter = nrUser($org, Role::Waiter, $venue, 'w');
        nrShift($waiter, $venue, $table);

        nrWait($table, $base);

        expect(Table::withoutGlobalScopes()->find($table->id)->status->value)->toBe('waiting')
            ->and(nrRows()->first()->status)->toBe(NotificationStatus::Suppressed)->and(nrRows()->first()->error)->toBe('outside_working_hours')
            ->and($this->fcm->sent)->toBe([]);
        $this->travelBack();
    });

    it('respects quiet hours of the rule, the manual hold and unknown tables', function () {
        $now = CarbonImmutable::parse(NR_BASE); // 19:00 in Almaty
        $this->travelTo($now);
        [$org, $venue] = nrWorld();
        $waiter = nrUser($org, Role::Waiter, $venue, 'w');
        nrShift($waiter, $venue);
        $engine = app(RuleEngine::class);

        Tenant::withoutScope(fn () => NotificationRule::where('venue_id', $venue->id)->where('type', 'wait_exceeded')->update(['quiet_hours' => json_encode(['from' => '18:00', 'to' => '20:00'])]));
        $engine->raise($venue, RuleType::WaitExceeded, nrTable($venue, ['status' => 'waiting']), [], null, true, $now);
        Tenant::withoutScope(fn () => NotificationRule::where('venue_id', $venue->id)->where('type', 'wait_exceeded')->update(['quiet_hours' => null]));
        $engine->raise($venue, RuleType::WaitExceeded, nrTable($venue, ['status' => 'waiting', 'status_locked_until' => $now->addMinute()]), [], null, true, $now);
        $engine->raise($venue, RuleType::WaitExceeded, nrTable($venue, ['status' => 'unknown']), [], null, true, $now);

        expect(nrRows()->pluck('error')->all())->toBe(['quiet_hours', 'table_locked', 'table_unknown'])->and($this->fcm->sent)->toBe([]);
        $this->travelBack();
    });

    it('sends device alerts even outside opening hours', function () {
        $now = CarbonImmutable::parse('2026-11-15T20:00:00Z');
        $this->travelTo($now);
        [$org, $venue] = nrWorld(['working_hours' => VenueDefaults::workingHours()]);
        $manager = nrUser($org, Role::Manager, $venue, 'm');
        $device = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id, 'status' => 'online', 'last_heartbeat_at' => $now->subMinutes(6), 'name' => 'box-1']));

        Artisan::call('devices:check-offline');

        $row = nrRows()->first();
        expect($row->user_id)->toBe($manager->id)->and($row->status)->toBe(NotificationStatus::Sent)->and($row->title)->toBe('Устройство box-1 не на связи')
            ->and($row->body)->toBe('Нет связи 6 мин. Проверьте интернет и питание')->and($row->data['device_id'])->toBe($device->id);
        $this->travelBack();
    });
});

describe('limits and grouping', function () {
    it('groups three alerts of one type within 60 s into one summary', function () {
        $now = CarbonImmutable::parse(NR_BASE);
        $this->travelTo($now);
        [$org, $venue] = nrWorld();
        $waiter = nrUser($org, Role::Waiter, $venue, 'w');
        nrShift($waiter, $venue);
        $engine = app(RuleEngine::class);
        $tables = collect(['T02', 'T05', 'T07', 'T09'])->map(fn ($n) => nrTable($venue, ['number' => $n, 'status' => 'waiting']));

        foreach ($tables as $i => $table) {
            $this->travelTo($now->addSeconds($i * 10));
            $engine->raise($venue, RuleType::WaitExceeded, $table, [], null, true, CarbonImmutable::now());
        }

        expect($this->fcm->titles())->toBe(['Стол T02: нужен официант', 'Стол T05: нужен официант', 'Несколько столов требуют внимания'])
            ->and($this->fcm->sent[2]['body'])->toBe('3 стола ждут официанта: T02, T05, T07');
        $rows = nrRows();
        expect($rows->where('data.kind', 'summary'))->toHaveCount(1)
            ->and($rows->where('error', 'grouped')->pluck('table_id')->all())->toBe([$tables[2]->id, $tables[3]->id]);

        // after the window a new alert is pushed alone again
        $this->travelTo($now->addSeconds(200));
        $engine->raise($venue, RuleType::WaitExceeded, nrTable($venue, ['number' => 'T11', 'status' => 'waiting']), [], null, true, CarbonImmutable::now());
        expect(end($this->fcm->sent)['title'])->toBe('Стол T11: нужен официант');
        $this->travelBack();
    });

    it('caps pushes at 30 per hour per person; the screen still shows them', function () {
        $now = CarbonImmutable::parse(NR_BASE);
        $this->travelTo($now);
        [$org, $venue] = nrWorld();
        $waiter = nrUser($org, Role::Waiter, $venue, 'w');
        nrShift($waiter, $venue);
        $engine = app(RuleEngine::class);

        // 30 tables, spread over 50 minutes so that grouping does not kick in
        foreach (range(1, 31) as $i) {
            $this->travelTo($now->addSeconds($i * 100));
            $engine->raise($venue, RuleType::WaitExceeded, nrTable($venue, ['number' => "Q$i", 'status' => 'waiting']), [], null, true, CarbonImmutable::now());
        }

        expect($this->fcm->sent)->toHaveCount(30)->and(nrRows()->last()->error)->toBe('quota')->and(nrRows()->last()->status)->toBe(NotificationStatus::Suppressed);
        Event::assertDispatchedTimes(AlertRaised::class, 31);

        // an hour later there is room again
        $this->travelTo($now->addSeconds(3200 + 3600));
        $engine->raise($venue, RuleType::WaitExceeded, nrTable($venue, ['number' => 'R1', 'status' => 'waiting']), [], null, true, CarbonImmutable::now());
        expect($this->fcm->sent)->toHaveCount(31);
        $this->travelBack();
    });
});

describe('other rule types', function () {
    it('raises cleaning_exceeded once per cleaning and closes it when the table is clean', function () {
        $now = CarbonImmutable::parse(NR_BASE);
        $this->travelTo($now);
        [$org, $venue] = nrWorld();
        $waiter = nrUser($org, Role::Waiter, $venue, 'w');
        nrShift($waiter, $venue);
        $table = nrTable($venue, ['number' => 'C1', 'status' => 'cleaning', 'status_since' => $now]);

        nrTick($now->addSeconds(599));
        expect(nrRows())->toHaveCount(0);
        nrTick($now->addSeconds(600));
        expect(nrRows())->toHaveCount(1)->and(nrRows()->first()->title)->toBe('Стол C1: нужна уборка')->and(nrRows()->first()->body)->toBe('Стол освободился 10 мин назад');
        nrTick($now->addSeconds(700)); // no second alert; repeat comes at +300
        expect(nrRows()->where('repeat_no', 0))->toHaveCount(1);

        Table::withoutGlobalScopes()->whereKey($table->id)->update(['status' => 'free']);
        nrTick($now->addSeconds(800));
        expect(nrRows()->every(fn ($n) => isset($n->data['resolved_at'])))->toBeTrue();
        $this->travelBack();
    });

    it('C30: long_stay is off by default and works when switched on', function () {
        $now = CarbonImmutable::parse(NR_BASE);
        $this->travelTo($now);
        [$org, $venue] = nrWorld();
        nrUser($org, Role::Host, $venue, 'h');
        $host = User::query()->latest('id')->first();
        nrShift($host, $venue);
        $engine = app(RuleEngine::class);
        $table = nrTable($venue, ['status' => 'serving']);

        expect($engine->raise($venue, RuleType::LongStay, $table, [], null, true, $now))->toBe(0);

        Tenant::withoutScope(fn () => NotificationRule::where('venue_id', $venue->id)->where('type', 'long_stay')->update(['is_active' => true]));
        expect($engine->raise($venue, RuleType::LongStay, $table, [], null, true, $now))->toBe(1)->and(nrRows()->first()->user_id)->toBe($host->id);
        $this->travelBack();
    });

    it('raises camera_offline after 300 s of a dead camera and closes it when the camera is back', function () {
        $now = CarbonImmutable::parse(NR_BASE);
        $this->travelTo($now);
        [$org, $venue] = nrWorld();
        $manager = nrUser($org, Role::Manager, $venue, 'm');
        $device = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id, 'status' => 'online', 'last_heartbeat_at' => $now]));
        $camera = Tenant::withoutScope(fn () => Camera::factory()->create(['edge_device_id' => $device->id, 'venue_id' => $venue->id, 'organization_id' => $org->id, 'name' => 'Hall-1', 'status' => 'online']));
        $health = app(DeviceHealth::class);
        $health->setCameraStatus($camera, CameraStatus::Offline, null, $now);

        nrTick($now->addSeconds(299));
        expect(nrRows())->toHaveCount(0);
        nrTick($now->addSeconds(300));
        expect(nrRows()->pluck('user_id')->all())->toBe([$manager->id])->and(nrRows()->first()->title)->toBe('Камера Hall-1 недоступна');

        $this->travelTo($now->addSeconds(400));
        $health->setCameraStatus(Camera::withoutGlobalScopes()->find($camera->id), CameraStatus::Online, null, CarbonImmutable::now());
        expect(isset(nrRows()->first()->data['resolved_at']))->toBeTrue();
        $this->travelBack();
    });

    it('writes the alert in the language of each person', function () {
        $base = CarbonImmutable::parse(NR_BASE);
        [$org, $venue] = nrWorld();
        $table = nrTable($venue, ['number' => 'T3']);
        $en = nrUser($org, Role::Waiter, $venue, 'en', locale: 'en');
        $tg = nrUser($org, Role::Waiter, $venue, 'tg', locale: 'tg');
        nrShift($en, $venue, $table);
        nrShift($tg, $venue, $table);

        nrWait($table, $base);

        $titles = nrRows()->pluck('title', 'user_id');
        expect($titles[$en->id])->toBe('Table T3: waiter needed')->and($titles[$tg->id])->toBe('Мизи T3: пешхизмат лозим аст');
        $this->travelBack();
    });
});

describe('delivery', function () {
    it('uses FCM for phones and Web Push for browsers, removes dead tokens, falls back to the screen', function () {
        $base = CarbonImmutable::parse(NR_BASE);
        [$org, $venue] = nrWorld();
        $table = nrTable($venue);
        $both = nrUser($org, Role::Waiter, $venue, 'phone-1');
        PushToken::create(['user_id' => $both->id, 'platform' => 'web', 'token' => 'browser-1', 'subscription' => ['endpoint' => 'https://push.example/b1', 'keys' => ['p256dh' => 'x', 'auth' => 'y']]]);
        PushToken::create(['user_id' => $both->id, 'platform' => 'android', 'token' => 'old-phone']);
        $screenOnly = nrUser($org, Role::Waiter, $venue);
        nrShift($both, $venue, $table);
        nrShift($screenOnly, $venue, $table);
        $this->fcm->dead = ['old-phone'];

        nrWait($table, $base);

        expect($this->fcm->sent[0]['tokens'])->toEqualCanonicalizing(['phone-1', 'old-phone'])->and($this->webpush->sent[0]['tokens'])->toBe(['browser-1'])
            ->and(PushToken::where('token', 'old-phone')->exists())->toBeFalse();
        $rows = nrRows()->keyBy('user_id');
        expect($rows[$both->id]->channel->value)->toBe('fcm')->and($rows[$both->id]->status)->toBe(NotificationStatus::Sent)
            ->and($rows[$screenOnly->id]->channel->value)->toBe('screen')->and($rows[$screenOnly->id]->status)->toBe(NotificationStatus::Sent);
        Event::assertDispatched(NotificationCreated::class, fn (NotificationCreated $e) => $e->userId === $screenOnly->id && $e->broadcastOn()->name === "private-user.{$screenOnly->id}");
        $this->travelBack();
    });

    it('records failures and channels that are not configured', function () {
        $base = CarbonImmutable::parse(NR_BASE);
        [$org, $venue] = nrWorld();
        $table = nrTable($venue);
        $waiter = nrUser($org, Role::Waiter, $venue, 'p');
        nrShift($waiter, $venue, $table);
        $this->fcm->answer = ChannelResult::failed('timeout');

        nrWait($table, $base);
        expect(nrRows()->first()->status)->toBe(NotificationStatus::Failed)->and(nrRows()->first()->error)->toBe('timeout');

        // the real channels without credentials suppress instead of failing
        $this->app->instance('notifications.channel.fcm', new FcmChannel);
        $row = nrRows()->first();
        $row->forceFill(['status' => NotificationStatus::Queued, 'error' => null])->save();
        app(NotificationSender::class)->deliver($row);
        expect($row->fresh()->status)->toBe(NotificationStatus::Suppressed)->and($row->fresh()->error)->toBe('fcm_not_configured');
        $this->travelBack();
    });

    it('builds the FCM message and the Web Push payload of docs/06 section 4.4', function () {
        $n = new Notification(['title' => 'Стол T02: нужен официант', 'body' => 'Гости ждут 5 мин', 'type' => 'wait_exceeded', 'table_id' => 12, 'data' => ['table_id' => 12, 'deep_link' => '/waiter/tables/12']]);
        $n->id = 'abc';

        $fcm = FcmChannel::message($n, 'tok');
        expect($fcm['token'])->toBe('tok')->and($fcm['notification'])->toBe(['title' => 'Стол T02: нужен официант', 'body' => 'Гости ждут 5 мин'])
            ->and($fcm['data'])->toBe(['table_id' => '12', 'deep_link' => '/waiter/tables/12', 'notification_id' => 'abc'])
            ->and($fcm['android']['notification'])->toBe(['channel_id' => 'alerts', 'sound' => 'alert.wav'])
            ->and($fcm['apns'])->toBe(['headers' => ['apns-priority' => '10'], 'payload' => ['aps' => ['sound' => 'alert.caf']]]);

        $wp = WebPushChannel::payload($n);
        expect($wp)->toMatchArray(['title' => 'Стол T02: нужен официант', 'tag' => 'table-12-wait_exceeded', 'renotify' => true, 'requireInteraction' => true])
            ->and(array_column($wp['actions'], 'action'))->toBe(['accept', 'on_my_way']);
    });
});

describe('working hours helper', function () {
    it('checks opening hours and quiet hours in the venue time zone', function () {
        $hours = ['sat' => [['10:00', '23:00']], 'sun' => [['12:00', '18:00']]];
        $at = fn (string $utc) => CarbonImmutable::parse($utc);

        expect(WorkingHours::isOpen($hours, 'Asia/Almaty', $at('2026-11-14T05:00:00Z')))->toBeTrue()   // Sat 10:00 local
            ->and(WorkingHours::isOpen($hours, 'Asia/Almaty', $at('2026-11-14T04:59:00Z')))->toBeFalse() // Sat 09:59
            ->and(WorkingHours::isOpen($hours, 'Asia/Almaty', $at('2026-11-14T18:00:00Z')))->toBeFalse() // Sat 23:00 (end excluded)
            ->and(WorkingHours::isOpen($hours, 'Asia/Almaty', $at('2026-11-16T05:00:00Z')))->toBeFalse() // Mon: closed
            ->and(WorkingHours::isOpen(null, 'Asia/Almaty', $at('2026-11-16T05:00:00Z')))->toBeTrue()
            ->and(WorkingHours::isQuiet(['from' => '01:00', 'to' => '09:00'], 'UTC', $at('2026-11-14T03:00:00Z')))->toBeTrue()
            ->and(WorkingHours::isQuiet(['from' => '22:00', 'to' => '06:00'], 'UTC', $at('2026-11-14T23:30:00Z')))->toBeTrue()
            ->and(WorkingHours::isQuiet(['from' => '22:00', 'to' => '06:00'], 'UTC', $at('2026-11-14T12:00:00Z')))->toBeFalse()
            ->and(WorkingHours::isQuiet(null, 'UTC', $at('2026-11-14T12:00:00Z')))->toBeFalse();
    });
});

describe('notification rules API', function () {
    it('lists the default rules and lets an owner add, change and delete rules with audit', function () {
        [$org, $venue] = nrWorld();
        $owner = nrUser($org, Role::Owner);
        $h = nrHeaders($owner, $org);
        $zone = Tenant::withoutScope(fn () => Zone::factory()->create(['venue_id' => $venue->id]));

        $list = $this->getJson("/api/v1/venues/{$venue->id}/notification-rules", $h)->assertOk()->assertJsonPath('meta.total', 5)->json('data');
        expect(collect($list)->firstWhere('type', 'wait_exceeded'))->toMatchArray(['repeat_seconds' => 180, 'max_repeats' => 3, 'recipient_roles' => ['waiter', 'host'], 'escalate_after_seconds' => 600, 'escalate_roles' => ['manager'], 'is_active' => true]);

        $id = $this->postJson("/api/v1/venues/{$venue->id}/notification-rules", ['type' => 'wait_exceeded', 'zone_id' => $zone->id, 'threshold_seconds' => 120, 'recipient_roles' => ['waiter'], 'quiet_hours' => ['from' => '01:00', 'to' => '09:00']], $h)
            ->assertCreated()->assertJsonPath('data.zone_id', $zone->id)->assertJsonPath('data.quiet_hours.from', '01:00')->assertJsonPath('data.quiet_hours.to', '09:00')->json('data.id');
        $this->postJson("/api/v1/venues/{$venue->id}/notification-rules", ['type' => 'wait_exceeded', 'zone_id' => $zone->id], $h)->assertStatus(422); // one per type and zone
        $this->postJson("/api/v1/venues/{$venue->id}/notification-rules", ['type' => 'wait_exceeded'], $h)->assertStatus(422);                         // venue-wide one exists

        $this->patchJson("/api/v1/notification-rules/$id", ['repeat_seconds' => 240, 'is_active' => false], $h)->assertOk()->assertJsonPath('data.repeat_seconds', 240)->assertJsonPath('data.is_active', false);
        $this->getJson("/api/v1/notification-rules/$id", $h)->assertOk()->assertJsonPath('data.type', 'wait_exceeded');
        $this->deleteJson("/api/v1/notification-rules/$id", [], $h)->assertNoContent();
        expect(AuditLog::withoutGlobalScopes()->whereIn('action', ['notification_rule.created', 'notification_rule.updated', 'notification_rule.deleted'])->count())->toBe(3);
    });

    it('validates the fields', function (array $body) {
        [$org, $venue] = nrWorld();
        $h = nrHeaders(nrUser($org, Role::Owner), $org);
        $id = Tenant::withoutScope(fn () => NotificationRule::where('venue_id', $venue->id)->where('type', 'wait_exceeded')->value('id'));

        $this->patchJson("/api/v1/notification-rules/$id", $body, $h)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    })->with([
        [['repeat_seconds' => 5]], [['max_repeats' => 11]], [['recipient_roles' => ['chef']]], [['recipient_roles' => []]],
        [['escalate_roles' => ['waiter']]], [['quiet_hours' => ['from' => '25:00', 'to' => '09:00']]], [['type' => 'party']], [['zone_id' => 999999]],
    ]);

    it('is for owners and managers only', function (Role $role, bool $allowed) {
        [$org, $venue] = nrWorld();
        $h = nrHeaders(nrUser($org, $role, $venue), $org);

        $res = $this->getJson("/api/v1/venues/{$venue->id}/notification-rules", $h);
        $allowed ? $res->assertOk() : $res->assertForbidden();
    })->with(['owner' => [Role::Owner, true], 'manager' => [Role::Manager, true], 'host' => [Role::Host, false], 'waiter' => [Role::Waiter, false]]);
});

describe('push token API', function () {
    it('registers, re-assigns and removes tokens', function () {
        [$org, $venue] = nrWorld();
        $a = nrUser($org, Role::Waiter, $venue);
        $b = nrUser($org, Role::Waiter, $venue);

        $this->postJson('/api/v1/devices/push-token', ['platform' => 'ios', 'token' => 'apns-1', 'device_name' => 'iPhone'], nrHeaders($a, $org))->assertCreated()->assertJsonPath('data.platform', 'ios');
        $this->postJson('/api/v1/devices/push-token', ['platform' => 'ios', 'token' => 'apns-1'], nrHeaders($a, $org))->assertOk();
        expect(PushToken::where('token', 'apns-1')->count())->toBe(1);

        $this->postJson('/api/v1/devices/push-token', ['platform' => 'ios', 'token' => 'apns-1'], ['Authorization' => 'Bearer '.$b->createToken('t')->plainTextToken])->assertOk();
        expect(PushToken::where('token', 'apns-1')->value('user_id'))->toBe($b->id); // the phone changed hands

        $this->deleteJson('/api/v1/devices/push-token', ['token' => 'apns-1'], nrHeaders($a, $org))->assertNoContent();
        expect(PushToken::where('token', 'apns-1')->exists())->toBeTrue(); // not a's token any more
        $this->deleteJson('/api/v1/devices/push-token', ['token' => 'apns-1'], nrHeaders($b, $org))->assertNoContent();
        expect(PushToken::where('token', 'apns-1')->exists())->toBeFalse();
    });

    it('validates platforms and web subscriptions', function () {
        [$org, $venue] = nrWorld();
        $h = nrHeaders(nrUser($org, Role::Waiter, $venue), $org);

        $this->postJson('/api/v1/devices/push-token', ['platform' => 'pager', 'token' => 'x'], $h)->assertStatus(422);
        $this->postJson('/api/v1/devices/push-token', ['platform' => 'web', 'token' => 'x'], $h)->assertStatus(422)->assertJsonValidationErrorFor('subscription', 'error.details');
        $this->postJson('/api/v1/devices/push-token', ['platform' => 'web', 'token' => 'x', 'subscription' => ['endpoint' => 'https://push.example/1', 'keys' => ['p256dh' => 'k', 'auth' => 'a']]], $h)->assertCreated();
        $this->postJson('/api/v1/devices/push-token', ['platform' => 'ios', 'token' => 'y'])->assertUnauthorized();
    });
});
