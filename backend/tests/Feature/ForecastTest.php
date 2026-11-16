<?php

use App\Enums\Role;
use App\Events\Broadcasting\HallSummaryUpdated;
use App\Events\Broadcasting\TableUpdated;
use App\Events\TableTransitioned;
use App\Listeners\BroadcastTableTransition;
use App\Models\Forecast;
use App\Models\Membership;
use App\Models\MetricsHourly;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Table;
use App\Models\TableSession;
use App\Models\User;
use App\Services\Forecast\ForecastClient;
use App\Services\Forecast\VenueForecast;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Support\AnalyticsFixture as Fx;

/** An occupied table: `$minutesAgo` minutes ago (UTC now = Monday 10:00Z, 15:00 in Asia/Almaty). */
function fzOccupy(array $fx, string $number, int $minutesAgo, string $status = 'serving'): TableSession
{
    $seated = CarbonImmutable::now()->subMinutes($minutesAgo);
    $table = $fx['tables'][$number];
    $session = Tenant::withoutScope(fn () => TableSession::create([
        'organization_id' => $fx['org']->id, 'venue_id' => $fx['venue']->id, 'table_id' => $table->id,
        'seated_at' => $seated, 'guests_peak' => 2, 'flags' => [], 'source' => 'ai',
    ]));
    Tenant::withoutScope(fn () => $table->forceFill(['status' => $status, 'status_since' => $seated, 'current_session_id' => $session->id])->save());

    return $session;
}

function fzCleaning(array $fx, string $number, int $secondsAgo): TableSession
{
    $started = CarbonImmutable::now()->subSeconds($secondsAgo);
    $table = $fx['tables'][$number];
    $session = Tenant::withoutScope(fn () => TableSession::create([
        'organization_id' => $fx['org']->id, 'venue_id' => $fx['venue']->id, 'table_id' => $table->id,
        'seated_at' => $started->subHour(), 'left_at' => $started, 'cleaning_started_at' => $started, 'guests_peak' => 2, 'flags' => [], 'source' => 'ai',
    ]));
    Tenant::withoutScope(fn () => $table->forceFill(['status' => 'cleaning', 'status_since' => $started, 'current_session_id' => $session->id])->save());

    return $session;
}

/** Replaces all stubs (Http::fake only appends, the first matching stub wins). */
function fzFake(array $stubs): void
{
    Http::swap(new Factory);
    Http::fake($stubs);
}

function fzHeaders(Organization $org, $venue, Role $role): array
{
    $user = User::factory()->create();
    Membership::factory()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'role' => $role, 'venue_id' => $role === Role::Owner ? null : $venue->id]);

    return ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Organization-Id' => (string) $org->id];
}

/** Answer of a working ai-service: every occupied table frees in 123 s. */
function fzAiAnswer(Request $request)
{
    $rows = array_map(function (array $t) use ($request) {
        $occupied = in_array($t['status'], ['seated', 'waiting', 'serving'], true);
        $now = CarbonImmutable::parse($request['now']);

        return [
            'table_id' => $t['table_id'], 'status' => $t['status'], 'remaining_seconds' => $occupied ? 123 : ($t['status'] === 'free' ? 0 : 60),
            'predicted_free_at' => $now->addSeconds($occupied ? 123 : 0)->format('Y-m-d\TH:i:s\Z'), 'method' => 'cohort_median',
            'soon_free' => $occupied, 'cohort_size' => 9,
        ];
    }, $request['tables']);
    $first = collect($rows)->first(fn ($r) => $r['soon_free']);

    return Http::response(['generated_at' => $request['now'], 'tables' => $rows, 'next_free' => $first ? ['table_id' => $first['table_id'], 'predicted_free_at' => $first['predicted_free_at']] : null]);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-16T10:00:00Z'));   // Monday, 15:00 in Asia/Almaty
    $this->fx = Fx::build();
    $this->org = $this->fx['org'];
    $this->venue = $this->fx['venue'];
    $this->owner = fzHeaders($this->org, $this->venue, Role::Owner);

    // docs/08 section 5: a cohort of 10 sessions of 60 minutes (weekdays, seated 14:00 local, guests 2)
    foreach (range(0, 9) as $i) {
        $day = CarbonImmutable::parse('2026-11-02')->addDays($i + intdiv($i, 5) * 2)->toDateString();   // two work weeks
        Fx::session($this->venue, $this->fx['tables']['T0'.(($i % 5) + 6)] ?? $this->fx['tables']['T10'], Fx::local('14:00', $day), Fx::local('15:00', $day), 60);
    }
    $this->hallState = fn () => $this->getJson("/api/v1/venues/{$this->venue->id}/hall-state", $this->owner);
});

describe('ForecastClient (docs/06 section 6, docs/08 section 5)', function () {
    it('forecasts the occupied tables from the cohort and finds next_free (PHP fallback without ai-service)', function () {
        fzOccupy($this->fx, 'T01', 45);
        fzOccupy($this->fx, 'T02', 20);
        fzOccupy($this->fx, 'T04', 55);
        Http::fake();

        $data = ($this->hallState)()->assertOk()->json('data');
        $byNumber = collect($data['tables'])->keyBy('number');

        expect($byNumber['T01'])->toMatchArray(['soon_free' => false, 'predicted_free_at' => '2026-11-16T10:15:00Z'])   // 60 - 45 min
            ->and($byNumber['T02'])->toMatchArray(['soon_free' => false, 'predicted_free_at' => '2026-11-16T10:40:00Z'])
            ->and($byNumber['T04'])->toMatchArray(['soon_free' => true, 'predicted_free_at' => '2026-11-16T10:05:00Z'])    // overdue-free: 300 s
            ->and($byNumber['T07'])->toMatchArray(['soon_free' => false, 'predicted_free_at' => null])
            ->and($data['next_free'])->toBe(['table_id' => $this->fx['tables']['T04']->id, 'predicted_free_at' => '2026-11-16T10:05:00Z']);
        Http::assertNothingSent();   // AI_SERVICE_URL is empty: nothing to call
    });

    it('uses the ai-service answer when it is available and signs the request', function () {
        config(['services.ai_service.url' => 'http://ai.test', 'services.ai_service.key' => 'secret-key']);
        fzOccupy($this->fx, 'T01', 45);
        Http::fake(['ai.test/forecast/table-release' => fn (Request $r) => fzAiAnswer($r)]);

        $data = ($this->hallState)()->assertOk()->json('data');
        $t01 = collect($data['tables'])->firstWhere('number', 'T01');

        expect($t01)->toMatchArray(['soon_free' => true, 'predicted_free_at' => '2026-11-16T10:02:03Z'])
            ->and($data['next_free'])->toBe(['table_id' => $this->fx['tables']['T01']->id, 'predicted_free_at' => '2026-11-16T10:02:03Z']);
        Http::assertSent(fn (Request $r) => $r->url() === 'http://ai.test/forecast/table-release' && $r->hasHeader('X-Internal-Key', 'secret-key')
            && count($r['tables']) === 10 && count($r['history']) >= 10 && in_array(3600, array_column($r['history'], 'service_seconds'), true)
            && collect($r['tables'])->firstWhere('table_id', $this->fx['tables']['T01']->id)['seated_at'] === '2026-11-16T09:15:00Z');
        expect(app(ForecastClient::class)->tables($this->venue->fresh())->source)->toBe('ai-service');
    });

    it('falls back to PHP when the ai-service is down and does not retry it for a minute', function () {
        config(['services.ai_service.url' => 'http://ai.test']);
        fzOccupy($this->fx, 'T01', 45);
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;

            throw new ConnectionException('refused');
        });

        $data = ($this->hallState)()->assertOk()->json('data');
        expect($calls)->toBe(1)
            ->and(collect($data['tables'])->firstWhere('number', 'T01')['predicted_free_at'])->toBe('2026-11-16T10:15:00Z')
            ->and(app(ForecastClient::class)->tables($this->venue->fresh())->source)->toBe('php');

        $this->travel(40)->seconds();   // cache of 30 s is over, the "down" mark (60 s) is not
        ($this->hallState)()->assertOk();
        expect($calls)->toBe(1);

        $this->travel(30)->seconds();
        ($this->hallState)()->assertOk();
        expect($calls)->toBe(2);
    });

    it('falls back to PHP on a 5xx or on an answer that does not fit', function () {
        config(['services.ai_service.url' => 'http://ai.test']);
        fzOccupy($this->fx, 'T01', 45);

        Http::fake(['ai.test/*' => Http::response('boom', 500)]);
        expect(app(ForecastClient::class)->tables($this->venue->fresh())->source)->toBe('php');

        Cache::flush();
        fzFake(['ai.test/*' => Http::response(['tables' => [['table_id' => 1]], 'next_free' => null])]);   // 1 row for 10 tables
        $forecast = app(ForecastClient::class)->tables($this->venue->fresh());
        expect($forecast->source)->toBe('php')->and($forecast->predictedFreeAt($this->fx['tables']['T01']->id))->toBe('2026-11-16T10:15:00Z');

        Cache::flush();
        fzFake(['ai.test/*' => Http::response('not json', 200)]);
        expect(app(ForecastClient::class)->tables($this->venue->fresh())->source)->toBe('php');
    });

    it('reads a cached forecast back from the database cache store (the store used outside tests)', function () {
        config(['cache.default' => 'database']);
        fzOccupy($this->fx, 'T01', 45);
        Http::fake();

        $first = app(ForecastClient::class)->tables($this->venue->fresh());
        $cached = app(ForecastClient::class)->tables($this->venue->fresh());   // second call is served from the cache

        expect($cached)->toBeInstanceOf(VenueForecast::class)
            ->and($cached->predictedFreeAt($this->fx['tables']['T01']->id))->toBe($first->predictedFreeAt($this->fx['tables']['T01']->id));
        ($this->hallState)()->assertOk();
    });

    it('caches the forecast of a venue for 30 seconds and drops it when a table changes', function () {
        config(['services.ai_service.url' => 'http://ai.test']);
        fzOccupy($this->fx, 'T01', 45);
        $calls = 0;
        Http::fake(['ai.test/forecast/table-release' => function (Request $r) use (&$calls) {
            $calls++;

            return fzAiAnswer($r);
        }]);

        ($this->hallState)()->assertOk();
        ($this->hallState)()->assertOk();
        expect($calls)->toBe(1);

        $this->travel(29)->seconds();
        ($this->hallState)()->assertOk();
        expect($calls)->toBe(1);

        $this->travel(2)->seconds();
        ($this->hallState)()->assertOk();
        expect($calls)->toBe(2);

        app(ForecastClient::class)->forget($this->venue->id);
        ($this->hallState)()->assertOk();
        expect($calls)->toBe(3);
    });

    it('predicts a cleaning table from the median cleaning time', function () {
        fzCleaning($this->fx, 'T03', 100);
        $row = collect(app(ForecastClient::class)->report($this->venue->fresh())['tables'])->firstWhere('number', 'T03');

        expect($row)->toMatchArray(['status' => 'cleaning', 'method' => 'cohort_median', 'predicted_free_at' => '2026-11-16T10:03:20Z', 'minutes_left' => 4]);
    });

    it('stores the forecast in `forecasts` at most once per session per 5 minutes', function () {
        $s1 = fzOccupy($this->fx, 'T01', 45);
        fzOccupy($this->fx, 'T02', 20);

        ($this->hallState)()->assertOk();
        $rows = Tenant::withoutScope(fn () => Forecast::query()->where('venue_id', $this->venue->id)->orderBy('table_id')->get());
        expect($rows)->toHaveCount(2)
            ->and($rows[0]->session_id)->toBe($s1->id)
            ->and($rows[0]->organization_id)->toBe($this->org->id)
            ->and($rows[0]->method)->toBe('cohort_median')
            ->and($rows[0]->predicted_free_at->utc()->format('Y-m-d\TH:i:s\Z'))->toBe('2026-11-16T10:15:00Z');

        $this->travel(60)->seconds();
        ($this->hallState)()->assertOk();
        expect(Tenant::withoutScope(fn () => Forecast::query()->count()))->toBe(2);

        $this->travel(5)->minutes();
        ($this->hallState)()->assertOk();
        expect(Tenant::withoutScope(fn () => Forecast::query()->count()))->toBe(4);
    });

    it('has no forecast without the `forecast` feature of the plan', function () {
        fzOccupy($this->fx, 'T01', 45);
        $plan = Plan::factory()->create(['limits' => ['history_days' => 90, 'forecast' => false, 'ai_reports' => true, 'waiter_kpi' => true, 'clips' => true]]);
        $this->org->forceFill(['plan_id' => $plan->id])->save();

        $data = ($this->hallState)()->assertOk()->json('data');
        expect($data['next_free'])->toBeNull()
            ->and(collect($data['tables'])->every(fn ($t) => $t['soon_free'] === false && $t['predicted_free_at'] === null))->toBeTrue();
        expect(Tenant::withoutScope(fn () => Forecast::query()->count()))->toBe(0);

        $this->getJson("/api/v1/analytics/forecast?venue_id={$this->venue->id}", $this->owner)
            ->assertStatus(402)->assertJsonPath('error.code', 'plan_limit_reached')->assertJsonPath('error.details.feature', 'forecast');
    });

    it('does not apply a forecast made for another status of the table', function () {
        fzOccupy($this->fx, 'T01', 45);
        $forecast = app(ForecastClient::class)->tables($this->venue->fresh());

        expect($forecast->overlay($this->fx['tables']['T01']->id, 'serving')['predicted_free_at'])->toBe('2026-11-16T10:15:00Z')
            ->and($forecast->overlay($this->fx['tables']['T01']->id, 'free'))->toBe(['soon_free' => false, 'predicted_free_at' => null]);
    });

    it('counts soon-free tables in the queue wait estimate', function () {
        fzOccupy($this->fx, 'T04', 55);   // 5 minutes left: soon_free
        $forecast = app(ForecastClient::class)->tables($this->venue->fresh());

        expect($forecast->soonFreeCount())->toBe(1);
    });
});

describe('GET /analytics/forecast (docs/03 section 8)', function () {
    it('returns tables by release time, next_free and no flow without two weeks of history', function () {
        fzOccupy($this->fx, 'T01', 45);
        fzOccupy($this->fx, 'T04', 55);
        fzCleaning($this->fx, 'T03', 100);

        $r = $this->getJson("/api/v1/analytics/forecast?venue_id={$this->venue->id}", $this->owner)->assertOk();
        $data = $r->json('data');

        expect(array_column($data['tables'], 'number'))->toBe(['T03', 'T04', 'T01'])
            ->and($data['tables'][1])->toBe([
                'table_id' => $this->fx['tables']['T04']->id, 'number' => 'T04', 'status' => 'serving',
                'predicted_free_at' => '2026-11-16T10:05:00Z', 'minutes_left' => 5, 'method' => 'cohort_median',
            ])
            ->and($data['next_free'])->toBe(['table_id' => $this->fx['tables']['T04']->id, 'predicted_free_at' => '2026-11-16T10:05:00Z'])
            ->and($data['flow_next_hours'])->toBeNull();
    });

    it('forecasts the flow of the next 6 hours from the hourly metrics', function () {
        $rows = [];
        $now = CarbonImmutable::now();
        for ($t = $now->startOfHour()->subDays(21); $t->lt($now->startOfHour()); $t = $t->addHour()) {
            $rows[] = [
                'organization_id' => $this->org->id, 'venue_id' => $this->venue->id, 'zone_id' => 0, 'bucket_start' => $t->format('Y-m-d H:i:s'),
                'guests_in' => 10, 'occupancy_avg' => 0.5, 'created_at' => $now, 'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            MetricsHourly::query()->insert($chunk);
        }

        $flow = $this->getJson("/api/v1/analytics/forecast?venue_id={$this->venue->id}", $this->owner)->assertOk()->json('data.flow_next_hours');

        expect($flow)->toHaveCount(6)
            ->and($flow[0])->toEqual(['hour' => '2026-11-16T11:00:00Z', 'expected_occupancy' => 0.5, 'expected_guests_in' => 10.0])
            ->and($flow[5]['hour'])->toBe('2026-11-16T16:00:00Z');
    });

    it('uses the ai-service for the flow and falls back to PHP if it fails', function () {
        config(['services.ai_service.url' => 'http://ai.test']);
        Http::fake([
            'ai.test/forecast/flow' => Http::response(['flow_next_hours' => [['hour' => '2026-11-16T11:00:00Z', 'expected_occupancy' => 0.9, 'expected_guests_in' => 40.0]], 'trend_k' => 1.0, 'reason' => null]),
            'ai.test/forecast/table-release' => fn (Request $r) => fzAiAnswer($r),
        ]);
        $flow = app(ForecastClient::class)->flow($this->venue->fresh());
        expect($flow['flow_next_hours'][0]['expected_guests_in'])->toEqual(40.0);

        Cache::flush();
        fzFake(['ai.test/*' => Http::response('', 503)]);
        expect(app(ForecastClient::class)->flow($this->venue->fresh()))->toMatchArray(['flow_next_hours' => null, 'reason' => 'insufficient_history']);
    });

    it('is open to the host (load/forecast), closed to waiters and installers', function () {
        $uri = "/api/v1/analytics/forecast?venue_id={$this->venue->id}";

        $this->getJson($uri, fzHeaders($this->org, $this->venue, Role::Host))->assertOk();
        $this->getJson($uri, fzHeaders($this->org, $this->venue, Role::Manager))->assertOk();
        $this->getJson($uri, fzHeaders($this->org, $this->venue, Role::Waiter))->assertForbidden();
        $this->getJson($uri, fzHeaders($this->org, $this->venue, Role::Installer))->assertForbidden();
        $this->getJson("/api/v1/analytics/forecast?venue_id={$this->venue->id}")->assertUnauthorized();
    });

    it('answers 404 for a venue of another organization', function () {
        $other = Fx::build();
        $this->getJson("/api/v1/analytics/forecast?venue_id={$other['venue']->id}", $this->owner)->assertNotFound();
    });
});

describe('forecast on the hall channel and in the Table resource', function () {
    it('shows soon_free and predicted_free_at in GET /venues/{id}/tables and /tables/{id}', function () {
        fzOccupy($this->fx, 'T04', 55);
        $id = $this->fx['tables']['T04']->id;

        $list = $this->getJson("/api/v1/venues/{$this->venue->id}/tables?per_page=50", $this->owner)->assertOk()->json('data');
        expect(collect($list)->firstWhere('id', $id))->toMatchArray(['soon_free' => true, 'predicted_free_at' => '2026-11-16T10:05:00Z']);

        $this->getJson("/api/v1/tables/{$id}", $this->owner)->assertOk()
            ->assertJsonPath('data.soon_free', true)->assertJsonPath('data.predicted_free_at', '2026-11-16T10:05:00Z')
            ->assertJsonMissingPath('soon_free');
    });

    it('sends next_free with HallSummaryUpdated and the forecast with TableUpdated when a table changes', function () {
        Event::fake([TableUpdated::class, HallSummaryUpdated::class]);
        $session = fzOccupy($this->fx, 'T04', 55);
        $table = Tenant::withoutScope(fn () => Table::query()->findOrFail($this->fx['tables']['T04']->id));
        $this->org->refresh();

        // a stale forecast is in the cache: the transition must drop it
        app(ForecastClient::class)->tables($this->venue->fresh());
        Tenant::withoutScope(fn () => $table->forceFill(['status' => 'cleaning', 'status_since' => now(), 'current_session_id' => $session->id])->save());
        $session->forceFill(['left_at' => now(), 'cleaning_started_at' => now()])->save();

        app(BroadcastTableTransition::class)->handle(new TableTransitioned($this->org->id, $this->venue->id, $table->id, [], true));

        Event::assertDispatched(HallSummaryUpdated::class, fn (HallSummaryUpdated $e) => $e->nextFree === null);   // no occupied table is left
        Event::assertDispatched(TableUpdated::class, fn (TableUpdated $e) => $e->table['status'] === 'cleaning' && $e->table['soon_free'] === true && $e->table['predicted_free_at'] === '2026-11-16T10:05:00Z');

        // another table is still served: it becomes next_free
        Event::fake([TableUpdated::class, HallSummaryUpdated::class]);
        fzOccupy($this->fx, 'T01', 45);
        app(BroadcastTableTransition::class)->handle(new TableTransitioned($this->org->id, $this->venue->id, $table->id, [], true));
        Event::assertDispatched(HallSummaryUpdated::class, fn (HallSummaryUpdated $e) => $e->nextFree === ['table_id' => $this->fx['tables']['T01']->id, 'predicted_free_at' => '2026-11-16T10:15:00Z']);
    });
});

describe('forecasts:purge (docs/02 section 12)', function () {
    it('deletes the forecasts older than 7 days', function () {
        $session = fzOccupy($this->fx, 'T01', 45);
        $row = fn (string $createdAt) => Tenant::withoutScope(fn () => Forecast::query()->create([
            'organization_id' => $this->org->id, 'venue_id' => $this->venue->id, 'table_id' => $session->table_id, 'session_id' => $session->id,
            'predicted_free_at' => now(), 'method' => 'default', 'created_at' => $createdAt,
        ]));
        $row('2026-11-08 09:59:00');
        $row('2026-11-10 10:00:00');

        $this->artisan('forecasts:purge')->assertSuccessful();

        expect(Tenant::withoutScope(fn () => Forecast::query()->count()))->toBe(1);
    });
});
