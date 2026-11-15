<?php

use App\Enums\TableStatus;
use App\Events\TableTransitioned;
use App\Jobs\ProcessObservationsBatch;
use App\Models\Camera;
use App\Models\EdgeDevice;
use App\Models\Organization;
use App\Models\Table;
use App\Models\TableEvent;
use App\Models\TableSession;
use App\Models\Venue;
use App\Services\Edge\DeviceActivation;
use App\Services\Tables\Observation;
use App\Services\Tables\ObservationProcessor;
use App\Support\Tenant;
use App\Support\VenueDefaults;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/** @return array{0: Organization, 1: Venue, 2: EdgeDevice, 3: Camera, 4: array<string, string>} */
function obsWorld(): array
{
    $org = Organization::factory()->create(['status' => 'active']);
    $venue = Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $org->id, 'settings' => VenueDefaults::settings(), 'privacy' => VenueDefaults::privacy()]));
    $device = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]));
    $camera = Tenant::withoutScope(fn () => Camera::factory()->create(['edge_device_id' => $device->id, 'venue_id' => $venue->id, 'organization_id' => $org->id]));
    $code = app(DeviceActivation::class)->issueCode($device);
    $token = test()->postJson('/api/edge/v1/activate', ['activation_code' => $code])->assertOk()->json('data.device_token');

    return [$org, $venue, $device, $camera, ['Authorization' => 'Bearer '.$token]];
}

function obsTable(Venue $venue, array $attrs = []): Table
{
    return Tenant::withoutScope(fn () => Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $venue->organization_id, 'status' => 'free', 'status_since' => now()->subDay()] + $attrs));
}

/** One wire-format observation; `$t` is seconds after `$base`. */
function obsItem(Table $table, Camera $camera, CarbonImmutable $base, float $t, int $g = 0, int $s = 0, ?bool $w = null, array $extra = []): array
{
    return [
        'uuid' => (string) Str::uuid(),
        'camera_id' => $camera->id,
        'table_id' => $table->id,
        'occurred_at' => $base->addMilliseconds((int) round($t * 1000))->format('Y-m-d\TH:i:s.v\Z'),
        'people_count' => $g + $s,
        'staff_count' => $s,
        'tableware' => $w,
        'confidence' => 0.9,
        'occluded' => false,
    ] + $extra;
}

/** The one-hour story used by several tests: sit, wait 300 s, served, leave, cleaned. Times every 10 s. */
function obsStory(Table $table, Camera $camera, CarbonImmutable $base): array
{
    $items = [];
    foreach (range(0, 300, 10) as $t) {
        $items[] = obsItem($table, $camera, $base, $t, g: 2);
    }
    foreach (range(310, 330, 10) as $t) {
        $items[] = obsItem($table, $camera, $base, $t, g: 2, s: 1);
    }
    foreach (range(340, 400, 10) as $t) {
        $items[] = obsItem($table, $camera, $base, $t, g: 0, w: true);
    }
    foreach (range(410, 450, 10) as $t) {
        $items[] = obsItem($table, $camera, $base, $t, g: 0, w: false);
    }

    return $items;
}

function obsSessions(Table $table): array
{
    return TableSession::withoutGlobalScopes()->where('table_id', $table->id)->orderBy('id')->get()->all();
}

function obsEventTypes(Table $table): array
{
    return TableEvent::withoutGlobalScopes()->where('table_id', $table->id)->orderBy('occurred_at')->orderBy('id')->pluck('type')->map(fn ($t) => $t->value)->all();
}

function obsFresh(Table $table): Table
{
    return Table::withoutGlobalScopes()->findOrFail($table->id);
}

/** A session reduced to offsets from `$base` so that tables with different bases can be compared. */
function obsShape(TableSession $s, CarbonImmutable $base): array
{
    $off = fn ($d) => $d === null ? null : round(($d->getTimestampMs() - $base->getTimestampMs()) / 1000, 3);

    return [
        'seated' => $off($s->seated_at), 'first_service' => $off($s->first_service_at), 'left' => $off($s->left_at),
        'cleaning_started' => $off($s->cleaning_started_at), 'cleaned' => $off($s->cleaned_at), 'closed' => $s->closed_at ? true : false,
        'peak' => $s->guests_peak, 'avg' => $s->guests_avg, 'wait' => $s->wait_seconds, 'service' => $s->service_seconds,
        'cleaning' => $s->cleaning_seconds, 'turnover' => $s->turnover_seconds, 'flags' => $s->flags,
    ];
}

describe('POST /edge/v1/observations', function () {
    it('accepts a batch, processes it and stores status, session and events', function () {
        [, $venue, , $camera, $edge] = obsWorld();
        $table = obsTable($venue);
        $base = CarbonImmutable::now()->subSeconds(60)->setMillisecond(0);
        $items = [];
        foreach (range(0, 20, 5) as $t) {
            $items[] = obsItem($table, $camera, $base, $t, g: 2);
        }

        $this->postJson('/api/edge/v1/observations', ['items' => $items], $edge)
            ->assertOk()
            ->assertHeader('X-Server-Time')
            ->assertExactJson(['data' => ['accepted' => 5, 'duplicates' => 0, 'rejected' => []]]);

        $t = obsFresh($table);
        expect($t->status)->toBe(TableStatus::Seated)
            ->and($t->current_session_id)->not->toBeNull()
            ->and($t->fsm_state['last_obs_at'])->toBe($base->addSeconds(20)->format('Y-m-d\TH:i:s.v\Z'));
        $sessions = obsSessions($table);
        expect($sessions)->toHaveCount(1)
            ->and($sessions[0]->seated_at->format('Y-m-d H:i:s'))->toBe($base->format('Y-m-d H:i:s'))
            ->and($sessions[0]->closed_at)->toBeNull()
            ->and($sessions[0]->guests_peak)->toBe(2)
            ->and($sessions[0]->source)->toBe('ai');
        expect(obsEventTypes($table))->toBe(['table.seated']);
        $event = TableEvent::withoutGlobalScopes()->where('table_id', $table->id)->first();
        expect($event->session_id)->toBe($sessions[0]->id)->and($event->camera_id)->toBe($camera->id)->and($event->from_status)->toBe('free')->and($event->to_status)->toBe('seated')
            ->and((float) $event->confidence)->toBe(0.9)->and($event->source->value)->toBe('ai');
    });

    it('keeps millisecond precision of occurred_at', function () {
        [, $venue, , $camera, $edge] = obsWorld();
        $table = obsTable($venue);
        $base = CarbonImmutable::now()->subSeconds(60)->setMillisecond(0);
        $items = [obsItem($table, $camera, $base, 0.4, g: 2), obsItem($table, $camera, $base, 10.4, g: 2), obsItem($table, $camera, $base, 20.4, g: 2)];

        $this->postJson('/api/edge/v1/observations', ['items' => $items], $edge)->assertOk();

        $event = TableEvent::withoutGlobalScopes()->where('table_id', $table->id)->firstOrFail();
        expect($event->occurred_at->format('v'))->toBe('400')
            ->and(obsSessions($table)[0]->seated_at->format('v'))->toBe('400');
    });

    it('answers before processing: the work is queued on the observations queue', function () {
        Queue::fake();
        [, $venue, , $camera, $edge] = obsWorld();
        $table = obsTable($venue);
        $base = CarbonImmutable::now()->subSeconds(30);

        $this->postJson('/api/edge/v1/observations', ['items' => [obsItem($table, $camera, $base, 0, g: 2)]], $edge)->assertOk()->assertJsonPath('data.accepted', 1);

        Queue::assertPushedOn('observations', ProcessObservationsBatch::class, fn (ProcessObservationsBatch $job) => count($job->items) === 1 && $job->items[0]['table_id'] === $table->id);
        expect(obsFresh($table)->fsm_state)->toBeNull();
    });

    it('C25: a repeated uuid is counted as a duplicate and processed once', function () {
        [, $venue, , $camera, $edge] = obsWorld();
        $table = obsTable($venue);
        $base = CarbonImmutable::now()->subSeconds(60);
        $items = array_map(fn ($t) => obsItem($table, $camera, $base, $t, g: 2), [0, 10, 20]);

        $this->postJson('/api/edge/v1/observations', ['items' => $items], $edge)->assertJsonPath('data.accepted', 3);
        $before = [obsEventTypes($table), obsFresh($table)->fsm_state];

        $this->postJson('/api/edge/v1/observations', ['items' => $items], $edge)
            ->assertOk()->assertExactJson(['data' => ['accepted' => 0, 'duplicates' => 3, 'rejected' => []]]);
        expect([obsEventTypes($table), obsFresh($table)->fsm_state])->toBe($before);

        // a duplicate inside one batch
        $fresh = obsItem($table, $camera, $base, 30, g: 2);
        $this->postJson('/api/edge/v1/observations', ['items' => [$fresh, $fresh]], $edge)->assertJsonPath('data.accepted', 1)->assertJsonPath('data.duplicates', 1);
    });

    it('C26: a batch in reverse order gives the same result as an ordered one', function () {
        [, $venue, , $camera, $edge] = obsWorld();
        $base = CarbonImmutable::now()->subSeconds(1800)->setMillisecond(0);
        [$ordered, $reversed] = [obsTable($venue, ['number' => 'A']), obsTable($venue, ['number' => 'B'])];

        $this->postJson('/api/edge/v1/observations', ['items' => obsStory($ordered, $camera, $base)], $edge)->assertOk();
        $this->postJson('/api/edge/v1/observations', ['items' => array_reverse(obsStory($reversed, $camera, $base))], $edge)->assertOk();

        expect(obsFresh($reversed)->status)->toBe(obsFresh($ordered)->status)
            ->and(array_map(fn ($s) => obsShape($s, $base), obsSessions($reversed)))->toBe(array_map(fn ($s) => obsShape($s, $base), obsSessions($ordered)))
            ->and(obsEventTypes($reversed))->toBe(obsEventTypes($ordered))->and(obsEventTypes($ordered))->toHaveCount(6);
    });

    it('C27: replaying an hour of offline observations gives the live result and raises no live events', function () {
        Event::fake([TableTransitioned::class]);
        [, $venue, , $camera, $edge] = obsWorld();
        $base = CarbonImmutable::now()->subHour()->setMillisecond(0);
        [$replayed, $chunked] = [obsTable($venue, ['number' => 'R']), obsTable($venue, ['number' => 'L'])];

        // one big replay vs. the same observations delivered in five chronological batches
        $this->postJson('/api/edge/v1/observations', ['items' => obsStory($replayed, $camera, $base)], $edge)->assertOk()->assertJsonPath('data.accepted', 46);
        foreach (array_chunk(obsStory($chunked, $camera, $base), 10) as $chunk) {
            $this->postJson('/api/edge/v1/observations', ['items' => $chunk], $edge)->assertOk();
        }

        $expected = [
            'seated' => 0.0, 'first_service' => 310.0, 'left' => 340.0, 'cleaning_started' => 340.0, 'cleaned' => 440.0, 'closed' => true,
            'peak' => 2, 'avg' => 2.0, 'wait' => 310, 'service' => 340, 'cleaning' => 100, 'turnover' => 100,
            'flags' => ['wait_exceeded' => true],
        ];
        foreach ([$replayed, $chunked] as $t) {
            expect(obsFresh($t)->status)->toBe(TableStatus::Free)
                ->and(obsFresh($t)->current_session_id)->toBeNull()
                ->and(array_map(fn ($s) => obsShape($s, $base), obsSessions($t)))->toBe([$expected])
                ->and(obsEventTypes($t))->toBe(['table.seated', 'table.wait_exceeded', 'table.service_started', 'table.guests_left', 'table.cleaning_started', 'table.cleaned']);
        }

        Event::assertDispatched(TableTransitioned::class);
        Event::assertNotDispatched(TableTransitioned::class, fn (TableTransitioned $e) => $e->live);
    });

    it('marks transitions of fresh observations as live', function () {
        Event::fake([TableTransitioned::class]);
        [, $venue, , $camera, $edge] = obsWorld();
        $table = obsTable($venue);
        $base = CarbonImmutable::now()->subSeconds(40);

        $this->postJson('/api/edge/v1/observations', ['items' => array_map(fn ($t) => obsItem($table, $camera, $base, $t, g: 2), [0, 10, 20])], $edge)->assertOk();

        Event::assertDispatched(TableTransitioned::class, fn (TableTransitioned $e) => $e->live && $e->tableId === $table->id && count($e->eventIds) === 1 && $e->venueId === $venue->id);
    });

    it('C21: an observation older than what the table has already seen is dropped and counted', function () {
        [, $venue, , $camera, $edge] = obsWorld();
        $table = obsTable($venue);
        $base = CarbonImmutable::now()->subSeconds(100);
        $this->postJson('/api/edge/v1/observations', ['items' => [obsItem($table, $camera, $base, 50, g: 2)]], $edge)->assertOk();

        $this->postJson('/api/edge/v1/observations', ['items' => [obsItem($table, $camera, $base, 10, g: 0)]], $edge)->assertOk()->assertJsonPath('data.accepted', 1);

        $state = obsFresh($table)->fsm_state;
        expect($state['late_dropped'])->toBe(1)->and($state['presence_since'])->not->toBeNull();
    });

    it('C28: observations for an inactive table are rejected', function () {
        [, $venue, , $camera, $edge] = obsWorld();
        $inactive = obsTable($venue, ['is_active' => false]);
        $active = obsTable($venue);
        $base = CarbonImmutable::now()->subSeconds(30);
        $bad = obsItem($inactive, $camera, $base, 0, g: 2);

        $this->postJson('/api/edge/v1/observations', ['items' => [$bad, obsItem($active, $camera, $base, 0, g: 2)]], $edge)
            ->assertOk()
            ->assertJsonPath('data.accepted', 1)
            ->assertJsonPath('data.rejected', [['uuid' => $bad['uuid'], 'reason' => 'inactive_table']]);
        expect(obsFresh($inactive)->fsm_state)->toBeNull();
    });

    it('rejects unknown tables, tables of other venues and organizations, foreign cameras', function () {
        [, $venue, $device, $camera, $edge] = obsWorld();
        $mine = obsTable($venue);
        $otherVenue = Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $venue->organization_id]));
        [, $foreignVenue, , $foreignCamera] = obsWorld();
        $base = CarbonImmutable::now()->subSeconds(30);
        $otherDeviceCamera = Tenant::withoutScope(fn () => Camera::factory()->create(['edge_device_id' => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $venue->organization_id])->id, 'venue_id' => $venue->id, 'organization_id' => $venue->organization_id]));

        $cases = [
            'unknown_table' => [
                obsItem((new Table)->forceFill(['id' => 999999]), $camera, $base, 0, g: 2),
                obsItem(obsTable($otherVenue), $camera, $base, 0, g: 2),
                obsItem(obsTable($foreignVenue), $camera, $base, 0, g: 2),
            ],
            'invalid_payload' => [
                obsItem($mine, $foreignCamera, $base, 0, g: 2),
                obsItem($mine, $otherDeviceCamera, $base, 0, g: 2),
            ],
        ];
        foreach ($cases as $reason => $items) {
            $res = $this->postJson('/api/edge/v1/observations', ['items' => $items], $edge)->assertOk()->assertJsonPath('data.accepted', 0);
            expect(collect($res->json('data.rejected'))->pluck('reason')->unique()->all())->toBe([$reason])->and($res->json('data.rejected'))->toHaveCount(count($items));
        }
        expect(obsFresh($mine)->fsm_state)->toBeNull();
    });

    it('rejects invalid items one by one and accepts the rest', function (array $override, string $why) {
        [, $venue, , $camera, $edge] = obsWorld();
        $table = obsTable($venue);
        $base = CarbonImmutable::now()->subSeconds(30);
        $good = obsItem($table, $camera, $base, 0, g: 2);
        $bad = array_replace(obsItem($table, $camera, $base, 5, g: 2), $override);

        $res = $this->postJson('/api/edge/v1/observations', ['items' => [$bad, $good]], $edge)->assertOk()->assertJsonPath('data.accepted', 1);

        expect($res->json('data.rejected'))->toHaveCount(1)->and($res->json('data.rejected.0.reason'))->toBe('invalid_payload');
    })->with([
        'people_count above 30' => [['people_count' => 31], 'range'],
        'negative people' => [['people_count' => -1, 'staff_count' => 0], 'range'],
        'staff above people' => [['people_count' => 1, 'staff_count' => 2], 'staff'],
        'confidence above 1' => [['confidence' => 1.2], 'confidence'],
        'confidence missing' => [['confidence' => null], 'confidence'],
        'bad uuid' => [['uuid' => 'not-a-uuid'], 'uuid'],
        'bad date' => [['occurred_at' => 'yesterday-ish'], 'date'],
        'tableware text' => [['tableware' => 'maybe'], 'tableware'],
    ]);

    it('rejects observations from the future and from before the 72 h window', function () {
        [, $venue, , $camera, $edge] = obsWorld();
        $table = obsTable($venue);
        $now = CarbonImmutable::now();
        $future = obsItem($table, $camera, $now->addSeconds(90), 0, g: 2);
        $tolerated = obsItem($table, $camera, $now->addSeconds(30), 0, g: 2);
        $ancient = obsItem($table, $camera, $now->subHours(73), 0, g: 2);
        $edgeOfWindow = obsItem($table, $camera, $now->subHours(71), 0, g: 2);

        $res = $this->postJson('/api/edge/v1/observations', ['items' => [$future, $tolerated, $ancient, $edgeOfWindow]], $edge)->assertOk()->assertJsonPath('data.accepted', 2);

        expect(collect($res->json('data.rejected'))->pluck('uuid')->all())->toBe([$future['uuid'], $ancient['uuid']]);
    });

    it('enforces the batch size and shape', function () {
        [, $venue, , $camera, $edge] = obsWorld();
        $table = obsTable($venue);
        $base = CarbonImmutable::now()->subSeconds(30);
        $mk = fn (int $n) => array_map(fn ($i) => obsItem($table, $camera, $base, $i * 0.01, g: 0), range(1, $n));

        $this->postJson('/api/edge/v1/observations', ['items' => $mk(201)], $edge)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->postJson('/api/edge/v1/observations', ['items' => []], $edge)->assertStatus(422);
        $this->postJson('/api/edge/v1/observations', [], $edge)->assertStatus(422);
        $this->postJson('/api/edge/v1/observations', ['items' => $mk(200)], $edge)->assertOk()->assertJsonPath('data.accepted', 200);
        $this->postJson('/api/edge/v1/observations', ['items' => ['garbage', 5, null]], $edge)->assertOk()->assertJsonPath('data.accepted', 0)->assertJsonCount(3, 'data.rejected');
    });

    it('requires an enabled device of a paying organization', function () {
        [$org, $venue, $device, $camera, $edge] = obsWorld();
        $table = obsTable($venue);
        $items = [obsItem($table, $camera, CarbonImmutable::now()->subSeconds(30), 0, g: 2)];

        $this->postJson('/api/edge/v1/observations', ['items' => $items])->assertUnauthorized();

        $org->update(['status' => 'suspended']);
        $this->postJson('/api/edge/v1/observations', ['items' => $items], $edge)->assertForbidden()->assertJsonPath('error.details.reason', 'subscription');
        $org->update(['status' => 'active']);

        $device->forceFill(['status' => 'disabled'])->save();
        $this->postJson('/api/edge/v1/observations', ['items' => $items], $edge)->assertForbidden()->assertJsonPath('error.details.reason', 'disabled');
        expect(obsFresh($table)->fsm_state)->toBeNull();
    });
});

describe('ObservationProcessor', function () {
    it('goes unknown after silence and recovers with the same session (tick + observation)', function () {
        [, $venue, , $camera, $edge] = obsWorld();
        $table = obsTable($venue);
        $base = CarbonImmutable::now()->subSeconds(200)->setMillisecond(0);
        $this->postJson('/api/edge/v1/observations', ['items' => array_map(fn ($t) => obsItem($table, $camera, $base, $t, g: 2), [0, 10, 20])], $edge)->assertOk();
        $sessionId = obsFresh($table)->current_session_id;
        $processor = app(ObservationProcessor::class);

        $processor->tick($table->id, false, $base->addSeconds(60));
        expect(obsFresh($table)->status)->toBe(TableStatus::Seated);

        $processor->tick($table->id, false, $base->addSeconds(70));
        $t = obsFresh($table);
        expect($t->status)->toBe(TableStatus::Unknown)->and($t->current_session_id)->toBe($sessionId)->and($t->fsm_state['status_before_unknown'])->toBe('seated')
            ->and(obsEventTypes($table))->toBe(['table.seated', 'table.unknown']);

        $this->postJson('/api/edge/v1/observations', ['items' => [obsItem($table, $camera, $base, 100, g: 2)]], $edge)->assertOk();
        expect(obsFresh($table)->status)->toBe(TableStatus::Seated)->and(obsFresh($table)->current_session_id)->toBe($sessionId)
            ->and(obsEventTypes($table))->toBe(['table.seated', 'table.unknown', 'table.recovered'])
            ->and(obsSessions($table))->toHaveCount(1);
    });

    it('ticks wait_exceeded without any new observation', function () {
        [, $venue, , $camera, $edge] = obsWorld();
        $table = obsTable($venue);
        $base = CarbonImmutable::now()->subSeconds(400)->setMillisecond(0);
        $this->postJson('/api/edge/v1/observations', ['items' => array_map(fn ($t) => obsItem($table, $camera, $base, $t, g: 2), [0, 10, 20, 280])], $edge)->assertOk();
        expect(obsFresh($table)->status)->toBe(TableStatus::Seated);

        app(ObservationProcessor::class)->tick($table->id, false, $base->addSeconds(305));

        expect(obsFresh($table)->status)->toBe(TableStatus::Waiting)->and(obsSessions($table)[0]->flags)->toBe(['wait_exceeded' => true]);
        $event = TableEvent::withoutGlobalScopes()->where('type', 'table.wait_exceeded')->firstOrFail();
        expect($event->occurred_at->format('Y-m-d H:i:s'))->toBe($base->addSeconds(300)->format('Y-m-d H:i:s'));
    });

    it('is idempotent: processing the same batch again changes nothing', function () {
        [, $venue, , $camera] = obsWorld();
        $table = obsTable($venue);
        $base = CarbonImmutable::now()->subSeconds(1800)->setMillisecond(0);
        $processor = app(ObservationProcessor::class);
        $observations = array_map(fn (array $i) => new Observation(CarbonImmutable::parse($i['occurred_at']), $i['people_count'], $i['staff_count'], $i['tableware'], 0.9, false, $camera->id, $i['uuid']), obsStory($table, $camera, $base));

        $processor->processBatch($table->id, $observations);
        $first = [obsEventTypes($table), array_map(fn ($s) => obsShape($s, $base), obsSessions($table)), obsFresh($table)->status];
        $processor->processBatch($table->id, $observations);

        expect([obsEventTypes($table), array_map(fn ($s) => obsShape($s, $base), obsSessions($table)), obsFresh($table)->status])->toBe($first);
    });

    it('opens at most one session per table over a long story with a second visit', function () {
        [, $venue, , $camera, $edge] = obsWorld();
        $table = obsTable($venue);
        $base = CarbonImmutable::now()->subSeconds(3000)->setMillisecond(0);
        $second = $base->addSeconds(600);
        $items = array_merge(obsStory($table, $camera, $base), obsStory($table, $camera, $second));

        $this->postJson('/api/edge/v1/observations', ['items' => $items], $edge)->assertOk();

        $sessions = obsSessions($table);
        expect($sessions)->toHaveCount(2)->and(collect($sessions)->every(fn ($s) => $s->closed_at !== null))->toBeTrue()
            ->and(obsFresh($table)->status)->toBe(TableStatus::Free)
            ->and(TableSession::withoutGlobalScopes()->where('table_id', $table->id)->whereNull('closed_at')->count())->toBe(0);
    });

    it('returns null for unknown tables and skips inactive ones', function () {
        [, $venue] = obsWorld();
        $inactive = obsTable($venue, ['is_active' => false]);
        $processor = app(ObservationProcessor::class);

        expect($processor->tick(987654))->toBeNull()
            ->and($processor->tick($inactive->id))->toBeNull()
            ->and($processor->processBatch(987654, []))->toBe(['applied' => 0, 'dropped' => 0, 'skipped' => 'unavailable']);
    });
});
