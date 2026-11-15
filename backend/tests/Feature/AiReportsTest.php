<?php

use App\Enums\Role;
use App\Models\AiReport;
use App\Models\AuditLog;
use App\Models\Membership;
use App\Models\MetricsHourly;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\User;
use App\Services\Analytics\RollupService;
use App\Services\Reports\AiReportGenerator;
use App\Services\Reports\ReportDataBuilder;
use App\Services\Reports\ReportTemplate;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\AnalyticsFixture as Fx;

function arHeaders(Organization $org, $venue, Role $role): array
{
    $user = User::factory()->create();
    Membership::factory()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'role' => $role, 'venue_id' => $role === Role::Owner ? null : $venue->id]);

    return ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Organization-Id' => (string) $org->id];
}

function arReports(): int
{
    return Tenant::withoutScope(fn () => AiReport::query()->count());
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-16T10:00:00Z'));   // Monday 15:00 in Asia/Almaty
    $this->fx = Fx::build();                                          // plan pro: ai_reports
    $this->org = $this->fx['org'];
    $this->venue = $this->fx['venue'];
    $this->owner = arHeaders($this->org, $this->venue, Role::Owner);
    app(RollupService::class)->day($this->venue, Fx::DATE);
    $this->body = ['venue_id' => $this->venue->id, 'period_type' => 'daily', 'period_start' => Fx::DATE];
    $this->generate = fn (array $over = [], ?array $headers = null) => $this->postJson('/api/v1/ai-reports/generate', $over + $this->body, $headers ?? $this->owner);
});

describe('POST /ai-reports/generate without an LLM key (template report)', function () {
    it('writes the daily template report from the numbers of docs/08 section 5', function () {
        $r = ($this->generate)()->assertCreated();

        $data = $r->json('data');
        expect($data)->toMatchArray(['venue_id' => $this->venue->id, 'period_type' => 'daily', 'period_start' => '2026-11-15', 'period_end' => '2026-11-15', 'language' => 'ru', 'model' => null])
            ->and($data['text'])->toContain('Отчёт за день 2026-11-15')->toContain('Превышений порога ожидания: 2')->toContain('стол T04 (до 8 мин)')
            ->and(mb_strlen($data['text']))->toBeLessThanOrEqual(1200)
            ->and($data['structured'])->toHaveKeys(['highlights', 'problems', 'recommendations'])
            ->and($data['structured']['recommendations'])->toHaveCount(3)
            ->and($data['created_at'])->toBe('2026-11-16T10:00:00Z');

        $row = Tenant::withoutScope(fn () => AiReport::query()->first());
        expect($row->organization_id)->toBe($this->org->id)->and($row->tokens_in)->toBeNull()->and($row->structured['problems'])->not->toBeEmpty();
    });

    it('writes it in ru, tg and en by the language of the venue', function (string $locale, string $title, string $problem) {
        $this->venue->forceFill(['locale' => $locale])->save();

        $r = ($this->generate)()->assertCreated();

        expect($r->json('data.language'))->toBe($locale)
            ->and($r->json('data.text'))->toContain($title)->toContain($problem);
    })->with([
        'ru' => ['ru', 'Отчёт за день 2026-11-15', 'Превышений порога ожидания: 2'],
        'tg' => ['tg', 'Ҳисобот барои рӯз 2026-11-15', 'Зиёдшавии ҳадди интизорӣ: 2'],
        'en' => ['en', 'Report for 2026-11-15', 'Wait threshold exceeded: 2'],
    ]);

    it('covers the Monday-Sunday week of a weekly report', function () {
        $r = ($this->generate)(['period_type' => 'weekly', 'period_start' => '2026-11-12'])->assertCreated();   // a Thursday

        expect($r->json('data'))->toMatchArray(['period_type' => 'weekly', 'period_start' => '2026-11-09', 'period_end' => '2026-11-15'])
            ->and($r->json('data.text'))->toContain('Отчёт за неделю 2026-11-09 - 2026-11-15');
    });

    it('replaces the report of the same period (200, one row)', function () {
        ($this->generate)()->assertCreated();
        $this->travel(1)->hours();
        ($this->generate)()->assertOk()->assertJsonPath('data.created_at', '2026-11-16T11:00:00Z');

        expect(arReports())->toBe(1);
    });

    it('formats numbers with one decimal and a decimal comma, and never exceeds 1200 characters', function () {
        $payload = [
            'language' => 'ru', 'period_type' => 'weekly', 'period_start' => '2026-11-09', 'period_end' => '2026-11-15',
            'metrics' => ['occupancy_pct' => 32.5, 'wait_avg_min' => 3.8, 'wait_p90_min' => 7.3, 'wait_exceeded_count' => 4, 'sessions_closed' => 31, 'guests_in' => 96],
            'comparison' => ['occupancy_change_pct' => 12.5, 'wait_avg_change_pct' => -4.0, 'wait_exceeded_change_pct' => 33.3, 'guests_in_change_pct' => 8.0],
            'problem_hours' => [['hour' => 13, 'wait_exceeded_count' => 3]],
            'problem_tables' => [['number' => '5', 'wait_max_min' => 12.5]],
            'anomalies' => [['metric' => 'wait', 'label' => '2026-11-15 13:00', 'z' => 2.4]],
        ];
        $t = (new ReportTemplate)->render($payload);

        expect($t['text'])->toContain('Загрузка зала: 32,5% (+12,5% к прошлому периоду)')->toContain('Ожидание официанта: в среднем 3,8 мин, в долгих случаях до 7,3 мин (-4% к прошлому периоду)')
            ->toContain('стол 5 (до 12,5 мин)')->toContain('отклонение z = 2,4');

        $payload['anomalies'] = array_map(fn ($i) => ['metric' => 'occupancy', 'label' => "2026-11-1{$i} 13:00", 'z' => 3.0 + $i], range(1, 9));
        $payload['problem_tables'] = array_map(fn ($i) => ['number' => "T{$i}", 'wait_max_min' => 10.0 + $i], range(1, 9));
        foreach (['ru', 'tg', 'en'] as $lang) {
            expect(mb_strlen((new ReportTemplate)->render(['language' => $lang] + $payload)['text']))->toBeLessThanOrEqual(1200);
        }
        expect(ReportTemplate::num(0.04, 'en'))->toBe('0')->and(ReportTemplate::num(-0.0, 'ru'))->toBe('0')->and(ReportTemplate::num(7.0, 'tg'))->toBe('7');
    });
});

describe('the ai-service', function () {
    it('is asked for the text and its answer, model and tokens are stored; only aggregates are sent', function () {
        config(['services.ai_service.url' => 'http://ai.test', 'services.ai_service.key' => 'secret-key']);
        Http::fake(['ai.test/reports/generate' => Http::response([
            'text' => 'LLM report text', 'structured' => ['highlights' => ['h'], 'problems' => ['p'], 'recommendations' => ['r1', 'r2', 'r3']],
            'tokens_in' => 410, 'tokens_out' => 120, 'model' => 'claude-sonnet-5-5', 'source' => 'llm',
        ])]);

        $r = ($this->generate)()->assertCreated();

        expect($r->json('data'))->toMatchArray(['text' => 'LLM report text', 'model' => 'claude-sonnet-5-5'])
            ->and($r->json('data.structured.recommendations'))->toBe(['r1', 'r2', 'r3']);
        expect(Tenant::withoutScope(fn () => AiReport::query()->first()))->tokens_in->toBe(410)->tokens_out->toBe(120);
        Http::assertSent(function (Request $req) {
            $json = $req->data();

            return $req->url() === 'http://ai.test/reports/generate' && $req->hasHeader('X-Internal-Key', 'secret-key')
                && $json['language'] === 'ru' && $json['period_type'] === 'daily' && $json['period_start'] === '2026-11-15' && $json['period_end'] === '2026-11-15'
                && $json['metrics']['wait_exceeded_count'] === 2 && $json['metrics']['sessions_closed'] === 5
                && $json['problem_tables'][0] === ['number' => 'T04', 'wait_max_min' => 8.0]
                && ! str_contains(json_encode($json), $this->venue->name) && ! str_contains(json_encode($json), $this->org->name);
        });
    });

    it('falls back to the template when the service is down, fails or answers with garbage', function () {
        config(['services.ai_service.url' => 'http://ai.test']);
        $swap = function (array $stubs) {
            Http::swap(new Factory);
            Http::fake($stubs);
        };

        foreach ([
            fn () => throw new ConnectionException('refused'),
            Http::response('boom', 500),
            Http::response(['text' => '', 'structured' => []]),
            Http::response('not json'),
        ] as $i => $stub) {
            $swap(['ai.test/*' => $stub]);
            $r = ($this->generate)(['period_start' => '2026-11-0'.($i + 1)])->assertCreated();   // a new period each time: no replacement

            expect($r->json('data.text'))->toContain('Отчёт за день')->and($r->json('data.model'))->toBeNull();
        }
    });
});

describe('manual limit and access', function () {
    it('allows 5 manual generations in 24 hours and answers 429 rate_limited for the 6th', function () {
        foreach (range(1, 5) as $i) {
            ($this->generate)(['period_start' => '2026-11-1'.$i])->assertSuccessful();
        }

        $r = ($this->generate)(['period_start' => '2026-11-06'])->assertStatus(429);
        expect($r->json('error.code'))->toBe('rate_limited')->and($r->json('error.details.limit'))->toBe(5)
            ->and($r->json('error.details.retry_after'))->toBe(86400)->and($r->headers->get('Retry-After'))->toBe('86400');
        expect(arReports())->toBe(5);

        // a replacement of an existing report counts as well
        ($this->generate)(['period_start' => '2026-11-01'])->assertStatus(429);

        $this->travel(23)->hours();
        ($this->generate)(['period_start' => '2026-11-06'])->assertStatus(429)->assertJsonPath('error.details.retry_after', 3600);

        $this->travel(61)->minutes();   // the first generation left the 24 h window
        ($this->generate)(['period_start' => '2026-11-06'])->assertCreated();
    });

    it('counts per organization, and the scheduled reports do not count', function () {
        $this->artisan('reports:generate', ['--venue' => $this->venue->id])->assertSuccessful();
        expect(arReports())->toBe(2);   // yesterday + the previous week (Monday)
        expect(app(AiReportGenerator::class)->manualCount($this->org->id))->toBe(0);

        foreach (range(1, 5) as $i) {
            ($this->generate)(['period_start' => '2026-11-0'.$i])->assertSuccessful();
        }
        ($this->generate)(['period_start' => '2026-11-06'])->assertStatus(429);

        $other = Fx::build();
        $this->postJson('/api/v1/ai-reports/generate', ['venue_id' => $other['venue']->id] + $this->body, arHeaders($other['org'], $other['venue'], Role::Owner))->assertCreated();
    });

    it('gives owners and managers the reports and denies host, waiter and installer', function () {
        $id = ($this->generate)()->assertCreated()->json('data.id');

        foreach ([Role::Manager] as $role) {
            $h = arHeaders($this->org, $this->venue, $role);
            $this->getJson("/api/v1/ai-reports?venue_id={$this->venue->id}", $h)->assertOk();
            $this->getJson("/api/v1/ai-reports/{$id}", $h)->assertOk();
            ($this->generate)(['period_start' => '2026-11-14'], $h)->assertCreated();
        }
        foreach ([Role::Host, Role::Waiter, Role::Installer] as $role) {
            $h = arHeaders($this->org, $this->venue, $role);
            $this->getJson("/api/v1/ai-reports?venue_id={$this->venue->id}", $h)->assertForbidden();
            $this->getJson("/api/v1/ai-reports/{$id}", $h)->assertForbidden();
            ($this->generate)([], $h)->assertForbidden();
        }
        $this->getJson("/api/v1/ai-reports?venue_id={$this->venue->id}")->assertUnauthorized();
    });

    it('is closed by the plan (feature ai_reports) with 402', function () {
        $id = ($this->generate)()->assertCreated()->json('data.id');
        $plan = Plan::factory()->create(['limits' => ['history_days' => 90, 'ai_reports' => false, 'forecast' => true, 'waiter_kpi' => true, 'clips' => true]]);
        $this->org->forceFill(['plan_id' => $plan->id])->save();

        foreach ([['GET', "/api/v1/ai-reports?venue_id={$this->venue->id}"], ['GET', "/api/v1/ai-reports/{$id}"], ['POST', '/api/v1/ai-reports/generate']] as [$method, $uri]) {
            $this->json($method, $uri, $method === 'POST' ? $this->body : [], $this->owner)
                ->assertStatus(402)->assertJsonPath('error.code', 'plan_limit_reached')->assertJsonPath('error.details.feature', 'ai_reports');
        }
        expect(arReports())->toBe(1);
    });

    it('answers 404 for a venue or a report of another organization and validates the input', function () {
        $other = Fx::build();
        $foreign = arHeaders($other['org'], $other['venue'], Role::Owner);
        $id = ($this->generate)()->assertCreated()->json('data.id');

        $this->getJson("/api/v1/ai-reports?venue_id={$other['venue']->id}", $this->owner)->assertNotFound();
        $this->getJson("/api/v1/ai-reports/{$id}", $foreign)->assertNotFound();
        ($this->generate)(['venue_id' => $other['venue']->id])->assertNotFound();

        $this->getJson('/api/v1/ai-reports', $this->owner)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->postJson('/api/v1/ai-reports/generate', ['venue_id' => $this->venue->id], $this->owner)->assertStatus(422);
        ($this->generate)(['period_type' => 'monthly'])->assertStatus(422);
        ($this->generate)(['period_start' => '16.11.2026'])->assertStatus(422);
        ($this->generate)(['period_start' => '2026-11-17'])->assertStatus(422);                  // tomorrow
        ($this->generate)(['period_start' => '2026-01-01'])->assertStatus(402)->assertJsonPath('error.details.feature', 'history_days');
    });

    it('lists the reports newest period first, filtered by period_type', function () {
        ($this->generate)(['period_start' => '2026-11-14'])->assertCreated();
        ($this->generate)(['period_start' => '2026-11-15'])->assertCreated();
        ($this->generate)(['period_type' => 'weekly', 'period_start' => '2026-11-15'])->assertCreated();

        $all = $this->getJson("/api/v1/ai-reports?venue_id={$this->venue->id}", $this->owner)->assertOk();
        expect(array_column($all->json('data'), 'period_start'))->toBe(['2026-11-15', '2026-11-14', '2026-11-09'])->and($all->json('meta.total'))->toBe(3);

        $weekly = $this->getJson("/api/v1/ai-reports?venue_id={$this->venue->id}&period_type=weekly", $this->owner)->assertOk();
        expect($weekly->json('data'))->toHaveCount(1)->and($weekly->json('data.0.period_type'))->toBe('weekly');
        $this->getJson("/api/v1/ai-reports?venue_id={$this->venue->id}&period_type=hourly", $this->owner)->assertStatus(422);
    });
});

describe('reports:generate (docs/01 section 7)', function () {
    it('writes yesterday and, on Monday, the previous week at 08:00 of the venue time, once', function () {
        $this->artisan('reports:generate', ['--now' => '2026-11-16 02:59'])->assertSuccessful();   // 07:59 in Almaty
        expect(arReports())->toBe(0);

        $this->artisan('reports:generate', ['--now' => '2026-11-16 03:00'])->expectsOutput('reports=2')->assertSuccessful();   // Monday 08:00
        $rows = Tenant::withoutScope(fn () => AiReport::query()->orderBy('period_type')->get());
        expect($rows->map(fn ($r) => [$r->period_type, $r->period_start->toDateString(), $r->period_end->toDateString()])->all())
            ->toBe([['daily', '2026-11-15', '2026-11-15'], ['weekly', '2026-11-09', '2026-11-15']]);
        expect(Tenant::withoutScope(fn () => AuditLog::query()->where('action', 'ai_report.generated')->where('after->manual', false)->count()))->toBe(2);

        $this->artisan('reports:generate', ['--now' => '2026-11-16 03:20'])->expectsOutput('reports=0')->assertSuccessful();   // same hour again
        expect(arReports())->toBe(2);
    });

    it('writes only the daily report on other weekdays, skips empty periods and plans without the feature', function () {
        $this->artisan('reports:generate', ['--now' => '2026-11-17 03:00'])->expectsOutput('reports=0')->assertSuccessful();   // Tuesday: yesterday (Monday) has no data
        expect(arReports())->toBe(0);

        // Monday is not Sunday: a session of Monday gives a Tuesday report, no weekly one
        Fx::session($this->venue, $this->fx['tables']['T01'], Fx::local('12:00', '2026-11-16'), Fx::local('13:00', '2026-11-16'), 100);
        app(RollupService::class)->day($this->venue, '2026-11-16');
        $this->artisan('reports:generate', ['--now' => '2026-11-17 03:00'])->expectsOutput('reports=1')->assertSuccessful();
        expect(Tenant::withoutScope(fn () => AiReport::query()->first()))->period_type->toBe('daily');

        $plan = Plan::factory()->create(['limits' => ['history_days' => 90, 'ai_reports' => false, 'forecast' => true, 'waiter_kpi' => true, 'clips' => true]]);
        $this->org->forceFill(['plan_id' => $plan->id])->save();
        $this->artisan('reports:generate', ['--now' => '2026-11-16 03:00'])->expectsOutput('reports=0')->assertSuccessful();
    });
});

describe('report data (docs/06 section 7)', function () {
    it('computes the percent change against the previous day', function () {
        Fx::session($this->venue, $this->fx['tables']['T06'], Fx::local('12:00', '2026-11-14'), Fx::local('13:00', '2026-11-14'), 90, exceeded: true);
        Fx::session($this->venue, $this->fx['tables']['T07'], Fx::local('13:00', '2026-11-14'), Fx::local('14:00', '2026-11-14'), 150);
        app(RollupService::class)->day($this->venue, '2026-11-14');

        $day = CarbonImmutable::parse('2026-11-15', 'Asia/Almaty');
        $p = app(ReportDataBuilder::class)->build($this->venue, 'daily', $day, $day, 'en');

        expect($p['metrics'])->toMatchArray(['wait_exceeded_count' => 2, 'sessions_closed' => 5])
            ->and($p['metrics']['wait_avg_min'])->toBe(3.4)       // (120 + 330 + 60 + 480 + 30) / 5 = 204 s
            ->and($p['metrics']['wait_p90_min'])->toBe(7.0)       // 420 s
            ->and($p['problem_hours'])->toBe([['hour' => 13, 'wait_exceeded_count' => 2]])
            ->and($p['problem_tables'][0])->toBe(['number' => 'T04', 'wait_max_min' => 8.0])
            ->and($p['comparison']['wait_exceeded_change_pct'])->toBe(100.0)   // 2 vs 1
            ->and($p['comparison']['wait_avg_change_pct'])->toBe(70.0);        // 204 s vs 120 s
    });

    it('reports hourly load and wait that deviate by |z| >= 2 from the previous 28 days', function () {
        $now = CarbonImmutable::now();
        $rows = [];
        for ($d = 2; $d <= 30; $d++) {   // 29 days before 2026-11-15 (local), hours 10..19 local
            foreach (range(10, 19) as $h) {
                $rows[] = ['bucket_start' => CarbonImmutable::parse('2026-11-15', 'Asia/Almaty')->subDays($d - 1)->setTime($h, 0)->utc(), 'occ' => 0.30 + (($h + $d) % 2) * 0.02];
            }
        }
        MetricsHourly::query()->insert(array_map(fn ($r) => [
            'organization_id' => $this->org->id, 'venue_id' => $this->venue->id, 'zone_id' => 0, 'bucket_start' => $r['bucket_start']->format('Y-m-d H:i:s'),
            'occupancy_avg' => $r['occ'], 'created_at' => $now, 'updated_at' => $now,
        ], $rows));
        // a spike at 15:00 local on the reported day (the rollup row of 13:00 already exists from the fixture)
        Tenant::withoutScope(fn () => MetricsHourly::query()->where('venue_id', $this->venue->id)->where('bucket_start', Fx::local('15:00')->format('Y-m-d H:i:s'))->delete());
        MetricsHourly::query()->insert([
            'organization_id' => $this->org->id, 'venue_id' => $this->venue->id, 'zone_id' => 0, 'bucket_start' => Fx::local('15:00')->format('Y-m-d H:i:s'),
            'occupancy_avg' => 0.95, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $day = CarbonImmutable::parse('2026-11-15', 'Asia/Almaty');
        $anomalies = app(ReportDataBuilder::class)->build($this->venue, 'daily', $day, $day, 'ru')['anomalies'];

        expect($anomalies[0])->toMatchArray(['metric' => 'occupancy', 'label' => '2026-11-15 15:00'])->and($anomalies[0]['z'])->toBeGreaterThan(2.0);
        expect(strlen($anomalies[0]['label']))->toBeLessThanOrEqual(40);

        // too short a baseline: no anomalies
        Tenant::withoutScope(fn () => MetricsHourly::query()->where('venue_id', $this->venue->id)->where('bucket_start', '<', Fx::local('00:00')->format('Y-m-d H:i:s'))->delete());
        expect(app(ReportDataBuilder::class)->build($this->venue, 'daily', $day, $day, 'ru')['anomalies'])->toBe([]);
    });
});
