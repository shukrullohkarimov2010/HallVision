<?php

use App\Enums\Role;
use App\Http\Controllers\Api\V1\AnalyticsExportController;
use App\Models\Camera;
use App\Models\CameraArea;
use App\Models\EdgeDevice;
use App\Models\FlowCount;
use App\Models\Membership;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\User;
use App\Models\Zone;
use App\Services\Analytics\RollupService;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Laravel\Sanctum\PersonalAccessToken;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\AnalyticsFixture as Fx;

/** Headers of a user with the role in the fixture venue. */
function anHeaders(Organization $org, $venue, Role $role): array
{
    $user = User::factory()->create(['name' => ucfirst($role->value).' '.$role->value]);
    Membership::factory()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'role' => $role, 'venue_id' => $role === Role::Owner ? null : $venue->id]);

    return ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Organization-Id' => (string) $org->id];
}

function anUser(array $headers): int
{
    return (int) PersonalAccessToken::findToken(substr($headers['Authorization'], 7))->tokenable_id;
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-16T10:00:00Z'));
    $this->fx = Fx::build();
    $this->venue = $this->fx['venue'];
    $this->org = $this->fx['org'];
    $this->owner = anHeaders($this->org, $this->venue, Role::Owner);
    $this->q = "venue_id={$this->venue->id}&from=2026-11-15&to=2026-11-15";
    app(RollupService::class)->day($this->venue, Fx::DATE);
});

describe('GET /analytics/occupancy', function () {
    it('returns the hourly series, the peak and the average', function () {
        $r = $this->getJson("/api/v1/analytics/occupancy?{$this->q}&granularity=hour", $this->owner)->assertOk();

        $r->assertJsonStructure(['data' => ['series' => [['bucket', 'occupancy', 'occupied_tables', 'guests_present_max']], 'peak' => ['bucket', 'occupancy'], 'avg_occupancy']]);
        $series = collect($r->json('data.series'))->keyBy('bucket');
        expect($series)->toHaveCount(13)
            ->and($series['2026-11-15T08:00:00Z'])->toBe(['bucket' => '2026-11-15T08:00:00Z', 'occupancy' => 0.325, 'occupied_tables' => 3.25, 'guests_present_max' => 10])
            ->and($r->json('data.peak'))->toBe(['bucket' => '2026-11-15T08:00:00Z', 'occupancy' => 0.325])
            ->and($r->json('data.avg_occupancy'))->toBe(0.0301);
    });

    it('returns days (local midnight) and weeks (Monday)', function () {
        $day = $this->getJson("/api/v1/analytics/occupancy?{$this->q}&granularity=day", $this->owner)->assertOk();
        expect($day->json('data.series'))->toHaveCount(1)
            ->and($day->json('data.series.0.bucket'))->toBe('2026-11-14T19:00:00Z')   // 2026-11-15 00:00 Asia/Almaty
            ->and($day->json('data.series.0.occupancy'))->toBe(0.0301);

        $week = $this->getJson("/api/v1/analytics/occupancy?{$this->q}&granularity=week", $this->owner)->assertOk();
        expect($week->json('data.series.0.bucket'))->toBe('2026-11-08T19:00:00Z');   // Monday 2026-11-09 00:00 local
    });

    it('chooses hours for up to 3 days and days above', function () {
        expect($this->getJson("/api/v1/analytics/occupancy?venue_id={$this->venue->id}&from=2026-11-13&to=2026-11-15", $this->owner)->json('data.series.0.bucket'))->toContain('T');
        $long = $this->getJson("/api/v1/analytics/occupancy?venue_id={$this->venue->id}&from=2026-11-10&to=2026-11-15", $this->owner)->assertOk();
        expect(collect($long->json('data.series'))->pluck('bucket')->all())->toBe(['2026-11-14T19:00:00Z']);
    });

    it('filters by zone', function () {
        $zone = Tenant::withoutScope(fn () => Zone::factory()->create(['venue_id' => $this->venue->id]));
        foreach (['T01', 'T02'] as $n) {
            $this->fx['tables'][$n]->forceFill(['zone_id' => $zone->id])->save();
        }
        app(RollupService::class)->day($this->venue, Fx::DATE);

        $r = $this->getJson("/api/v1/analytics/occupancy?{$this->q}&granularity=hour&zone_id={$zone->id}", $this->owner)->assertOk();
        expect(collect($r->json('data.series'))->firstWhere('bucket', '2026-11-15T08:00:00Z')['occupancy'])->toBe(0.8333);

        $this->getJson("/api/v1/analytics/occupancy?{$this->q}&zone_id=999999", $this->owner)->assertNotFound();
    });
});

describe('GET /analytics/waiting', function () {
    it('agrees with the occupancy numbers and the reference table', function () {
        $r = $this->getJson("/api/v1/analytics/waiting?{$this->q}&granularity=hour", $this->owner)->assertOk();

        $r->assertJsonStructure(['data' => ['avg_sec', 'p50_sec', 'p90_sec', 'exceeded_share', 'exceeded_count', 'series', 'reaction' => ['avg_sec', 'p90_sec']]]);
        expect($r->json('data.avg_sec'))->toBe(204)->and($r->json('data.p50_sec'))->toBe(120)->and($r->json('data.p90_sec'))->toBe(420)
            ->and($r->json('data.exceeded_share'))->toBe(0.4)->and($r->json('data.exceeded_count'))->toBe(2)
            ->and($r->json('data.reaction'))->toBe(['avg_sec' => null, 'p90_sec' => null]);
        $hour = collect($r->json('data.series'))->firstWhere('bucket', '2026-11-15T08:00:00Z');
        expect($hour)->toBe(['bucket' => '2026-11-15T08:00:00Z', 'avg_sec' => 225, 'p90_sec' => 435, 'exceeded_count' => 2, 'sessions' => 4]);
    });

    it('measures the reaction of the waiters from the acknowledged first alerts', function () {
        $waiter = anHeaders($this->org, $this->venue, Role::Waiter);
        $uid = anUser($waiter);
        foreach ([30, 90, 60] as $sec) {
            Tenant::withoutScope(fn () => Notification::create([
                'organization_id' => $this->org->id, 'venue_id' => $this->venue->id, 'user_id' => $uid, 'type' => 'wait_exceeded', 'title' => 't', 'body' => 'b',
                'data' => ['kind' => 'alert'], 'channel' => 'fcm', 'status' => 'sent', 'repeat_no' => 0, 'ack_action' => 'accepted', 'response_seconds' => $sec,
                'created_at' => Fx::local('13:10'), 'updated_at' => Fx::local('13:10'),
            ]));
        }

        $r = $this->getJson("/api/v1/analytics/waiting?{$this->q}", $this->owner)->assertOk();
        expect($r->json('data.reaction'))->toBe(['avg_sec' => 60, 'p90_sec' => 84]);
    });

    it('is null-safe without sessions', function () {
        $r = $this->getJson("/api/v1/analytics/waiting?venue_id={$this->venue->id}&from=2026-11-01&to=2026-11-02", $this->owner)->assertOk();
        expect($r->json('data.avg_sec'))->toBeNull()->and($r->json('data.exceeded_share'))->toBeNull()->and($r->json('data.exceeded_count'))->toBe(0);
    });
});

describe('GET /analytics/turnover', function () {
    it('summarizes the closed sessions and groups them by table', function () {
        $r = $this->getJson("/api/v1/analytics/turnover?{$this->q}", $this->owner)->assertOk();

        expect($r->json('data.sessions'))->toBe(5)->and($r->json('data.avg_stay_sec'))->toBe(2820)
            ->and($r->json('data.avg_cleaning_sec'))->toBe(300)->and($r->json('data.avg_idle_sec'))->toBe(300)
            ->and($r->json('data.turns_per_table'))->toBe(0.5)
            ->and(collect($r->json('data.by_table'))->pluck('number')->sort()->values()->all())->toBe(['T01', 'T02', 'T03', 'T04', 'T05'])
            ->and(collect($r->json('data.by_table'))->firstWhere('number', 'T03'))->toMatchArray(['sessions' => 1, 'avg_stay_sec' => 2400]);
    });
});

describe('GET /analytics/flow', function () {
    it('falls back to the sessions when there is no entrance line', function () {
        $r = $this->getJson("/api/v1/analytics/flow?{$this->q}&granularity=hour", $this->owner)->assertOk();

        expect($r->json('data.in_total'))->toBe(10)->and($r->json('data.queue'))->toBeNull();
        $hour = collect($r->json('data.series'))->firstWhere('bucket', '2026-11-15T08:00:00Z');
        expect($hour)->toBe(['bucket' => '2026-11-15T08:00:00Z', 'in' => 8, 'out' => null, 'present_max' => 10, 'queue_max' => null]);
    });

    it('reads the entrance line and the queue from the flow buckets', function () {
        $device = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $this->venue->id, 'organization_id' => $this->org->id]));
        $camera = Tenant::withoutScope(fn () => Camera::factory()->create(['edge_device_id' => $device->id, 'venue_id' => $this->venue->id, 'organization_id' => $this->org->id]));
        $line = Tenant::withoutScope(fn () => CameraArea::create(['organization_id' => $this->org->id, 'camera_id' => $camera->id, 'type' => 'entrance_line', 'name' => 'door', 'geometry' => ['p1' => [0.1, 0.9], 'p2' => [0.4, 0.9], 'in_side' => 'left']]));
        $queue = Tenant::withoutScope(fn () => CameraArea::create(['organization_id' => $this->org->id, 'camera_id' => $camera->id, 'type' => 'queue_area', 'name' => 'q', 'geometry' => ['polygon' => [[0.1, 0.1], [0.5, 0.1], [0.5, 0.5]]]]));
        $put = fn ($area, string $hm, array $v) => Tenant::withoutScope(fn () => FlowCount::create(['organization_id' => $this->org->id, 'venue_id' => $this->venue->id, 'camera_id' => $camera->id, 'area_id' => $area->id, 'bucket_start' => Fx::local($hm)] + $v));
        $put($line, '13:05', ['in_count' => 3, 'out_count' => 1, 'present_max' => 5]);
        $put($line, '13:40', ['in_count' => 4, 'out_count' => 2, 'present_max' => 9]);
        $put($line, '14:10', ['in_count' => 6, 'out_count' => 0, 'present_max' => 4]);
        $put($queue, '13:20', ['queue_avg' => 2.0, 'queue_max' => 5]);
        $put($queue, '13:50', ['queue_avg' => 4.0, 'queue_max' => 7]);

        $r = $this->getJson("/api/v1/analytics/flow?{$this->q}&granularity=hour", $this->owner)->assertOk();
        expect($r->json('data.in_total'))->toBe(13)
            ->and(collect($r->json('data.series'))->firstWhere('bucket', '2026-11-15T08:00:00Z'))->toBe(['bucket' => '2026-11-15T08:00:00Z', 'in' => 7, 'out' => 3, 'present_max' => 9, 'queue_max' => 7])
            ->and($r->json('data.queue'))->toBe(['avg_len' => 3, 'max_len' => 7, 'avg_wait_min' => 15]);   // 3.0 * default gap 5 min

        $day = $this->getJson("/api/v1/analytics/flow?{$this->q}&granularity=day", $this->owner)->assertOk();
        expect($day->json('data.series.0.in'))->toBe(13)->and($day->json('data.series.0.bucket'))->toBe('2026-11-14T19:00:00Z');
    });
});

describe('GET /analytics/hourly-profile', function () {
    it('averages the load by weekday and hour and needs two observations', function () {
        $one = $this->getJson("/api/v1/analytics/hourly-profile?venue_id={$this->venue->id}&from=2026-11-15&to=2026-11-15", $this->owner)->assertOk();
        expect(collect($one->json('data.matrix'))->every(fn ($c) => $c['occupancy'] === null))->toBeTrue();

        // the same Sunday one week earlier
        foreach (Fx::SESSIONS as [$number, $seated, $left, $wait, $exceeded]) {
            Fx::session($this->venue, $this->fx['tables'][$number], Fx::local($seated, '2026-11-08'), Fx::local($left, '2026-11-08'), $wait, $exceeded);
        }
        app(RollupService::class)->day($this->venue, '2026-11-08');

        $two = $this->getJson("/api/v1/analytics/hourly-profile?venue_id={$this->venue->id}&from=2026-11-01&to=2026-11-15", $this->owner)->assertOk();
        $cell = collect($two->json('data.matrix'))->first(fn ($c) => $c['dow'] === 7 && $c['hour'] === 13);
        expect($cell)->toBe(['dow' => 7, 'hour' => 13, 'occupancy' => 0.325])
            ->and(collect($two->json('data.matrix'))->pluck('dow')->unique()->all())->toBe([7]);
    });
});

describe('GET /analytics/waiters', function () {
    it('lists the KPI of all waiters for the manager and only own KPI for a waiter', function () {
        $w1 = anHeaders($this->org, $this->venue, Role::Waiter);
        $w2 = anHeaders($this->org, $this->venue, Role::Waiter);
        foreach ([[$w1, 'accepted', 40], [$w1, 'on_my_way', 20], [$w2, 'accepted', 100]] as [$h, $ack, $sec]) {
            Tenant::withoutScope(fn () => Notification::create([
                'organization_id' => $this->org->id, 'venue_id' => $this->venue->id, 'user_id' => anUser($h), 'type' => 'wait_exceeded', 'title' => 't', 'body' => 'b',
                'data' => ['kind' => 'alert'], 'channel' => 'fcm', 'status' => 'sent', 'repeat_no' => 0, 'ack_action' => $ack, 'response_seconds' => $sec,
                'created_at' => Fx::local('13:10'), 'updated_at' => Fx::local('13:10'),
            ]));
        }
        app(RollupService::class)->day($this->venue, Fx::DATE);

        $all = $this->getJson("/api/v1/analytics/waiters?{$this->q}", anHeaders($this->org, $this->venue, Role::Manager))->assertOk();
        expect($all->json('data.waiters'))->toHaveCount(2);
        $mine = collect($all->json('data.waiters'))->firstWhere('user.id', anUser($w1));
        expect($mine)->toMatchArray(['alerts_received' => 2, 'alerts_accepted' => 1, 'response_avg_sec' => 30, 'response_p90_sec' => 38, 'sessions_served' => 0, 'false_alarms' => 0]);

        $own = $this->getJson("/api/v1/analytics/waiters?{$this->q}", $w2)->assertOk();
        expect($own->json('data.waiters'))->toHaveCount(1)->and($own->json('data.waiters.0.user.id'))->toBe(anUser($w2))->and($own->json('data.waiters.0.response_avg_sec'))->toBe(100);
    });

    it('is closed by the plan (waiter_kpi)', function () {
        $this->org->forceFill(['plan_id' => Plan::where('code', 'starter')->value('id')])->save();

        $this->getJson("/api/v1/analytics/waiters?{$this->q}", $this->owner)->assertStatus(402)
            ->assertJsonPath('error.code', 'plan_limit_reached')->assertJsonPath('error.details.feature', 'waiter_kpi');
    });
});

describe('heatmap', function () {
    it('answers 501 not_implemented to those who may see analytics', function () {
        $this->getJson("/api/v1/analytics/heatmap?{$this->q}", $this->owner)->assertStatus(501)->assertJsonPath('error.code', 'not_implemented');
        $this->getJson("/api/v1/analytics/heatmap?{$this->q}", anHeaders($this->org, $this->venue, Role::Host))->assertForbidden();
    });
});

describe('permissions (docs/03 section 3)', function () {
    it('gives each role exactly its part of the analytics', function (Role $role, array $allowed) {
        $h = anHeaders($this->org, $this->venue, $role);
        $paths = ['occupancy', 'hourly-profile', 'waiting', 'turnover', 'flow', 'waiters', 'export?type=occupancy&format=csv'];

        foreach ($paths as $path) {
            $sep = str_contains($path, '?') ? '&' : '?';
            $status = $this->getJson("/api/v1/analytics/{$path}{$sep}{$this->q}", $h)->getStatusCode();
            $name = explode('?', $path)[0];
            expect($status === 200)->toBe(in_array($name, $allowed, true), "{$role->value} {$name} -> {$status}");
            if (! in_array($name, $allowed, true)) {
                expect($status)->toBe(403);
            }
        }
    })->with([
        'owner' => [Role::Owner, ['occupancy', 'hourly-profile', 'waiting', 'turnover', 'flow', 'waiters', 'export']],
        'manager' => [Role::Manager, ['occupancy', 'hourly-profile', 'waiting', 'turnover', 'flow', 'waiters', 'export']],
        'host' => [Role::Host, ['occupancy', 'hourly-profile']],
        'waiter' => [Role::Waiter, ['waiters']],
        'installer' => [Role::Installer, []],
    ]);

    it('answers 404 for a foreign venue and 422 without venue_id', function () {
        $other = Fx::build();
        $this->getJson("/api/v1/analytics/occupancy?venue_id={$other['venue']->id}", $this->owner)->assertNotFound();
        $this->getJson('/api/v1/analytics/occupancy', $this->owner)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    });

    it('requires authentication', function () {
        $this->getJson("/api/v1/analytics/occupancy?{$this->q}")->assertUnauthorized();
    });
});

describe('range and history depth', function () {
    it('validates the dates', function () {
        $v = $this->venue->id;
        $this->getJson("/api/v1/analytics/occupancy?venue_id={$v}&from=2026-11-15&to=2026-11-10", $this->owner)->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['to']]]);
        $this->getJson("/api/v1/analytics/occupancy?venue_id={$v}&from=15.11.2026", $this->owner)->assertStatus(422);
        $this->getJson("/api/v1/analytics/occupancy?venue_id={$v}&granularity=minute", $this->owner)->assertStatus(422);
        $this->getJson("/api/v1/analytics/occupancy?venue_id={$v}&from=2025-11-14&to=2026-11-16", $this->owner)->assertStatus(422);   // 368 days
    });

    it('limits the depth by the history_days of the plan with 402', function () {
        $this->org->forceFill(['plan_id' => Plan::where('code', 'starter')->value('id')])->save();   // 30 days
        $v = $this->venue->id;

        $this->getJson("/api/v1/analytics/occupancy?venue_id={$v}&from=2026-10-17&to=2026-11-15", $this->owner)->assertOk();   // exactly 30 days back
        $this->getJson("/api/v1/analytics/occupancy?venue_id={$v}&from=2026-10-16&to=2026-11-15", $this->owner)
            ->assertStatus(402)->assertJsonPath('error.code', 'plan_limit_reached')->assertJsonPath('error.details.limit', 30);

        $this->org->forceFill(['plan_id' => Plan::where('code', 'pro')->value('id')])->save();   // 180 days
        $this->getJson("/api/v1/analytics/occupancy?venue_id={$v}&from=2026-06-01&to=2026-11-15", $this->owner)->assertOk();
    });
});

describe('GET /analytics/export', function () {
    function anCsv(string $content): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);

        return array_map('str_getcsv', array_filter(explode("\n", str_replace("\r", '', $content))));
    }

    it('exports every type as CSV with a BOM and UTC timestamps', function () {
        $r = $this->get("/api/v1/analytics/export?{$this->q}&type=occupancy&format=csv&granularity=hour", $this->owner)->assertOk();
        expect($r->headers->get('Content-Type'))->toContain('text/csv')->and($r->headers->get('Content-Disposition'))->toContain('hallvision-occupancy-');
        $rows = anCsv($r->streamedContent());
        expect(str_starts_with($r->streamedContent(), "\xEF\xBB\xBF"))->toBeTrue()
            ->and($rows[0])->toBe(['bucket', 'occupancy', 'occupied_tables', 'guests_present_max', 'sessions_started', 'guests_in'])
            ->and($rows)->toHaveCount(14)
            ->and(collect($rows)->firstWhere(0, '2026-11-15T08:00:00Z'))->toBe(['2026-11-15T08:00:00Z', '0.325', '3.25', '10', '4', '8']);

        $waiting = anCsv($this->get("/api/v1/analytics/export?{$this->q}&type=waiting&format=csv&granularity=day", $this->owner)->streamedContent());
        expect($waiting[1])->toBe(['2026-11-14T19:00:00Z', '5', '204', '420', '2']);

        $turnover = anCsv($this->get("/api/v1/analytics/export?{$this->q}&type=turnover&format=csv&granularity=day", $this->owner)->streamedContent());
        expect($turnover[1])->toBe(['2026-11-14T19:00:00Z', '5', '300', '300']);

        $sessions = anCsv($this->get("/api/v1/analytics/export?{$this->q}&type=sessions&format=csv", $this->owner)->streamedContent());
        expect($sessions)->toHaveCount(6)->and($sessions[1][1])->toBe('T01')->and($sessions[1][2])->toBe('2026-11-15T07:40:00Z')->and($sessions[2][12])->toBe('1');

        $events = anCsv($this->get("/api/v1/analytics/export?{$this->q}&type=events&format=csv", $this->owner)->streamedContent());
        expect($events)->toHaveCount(1)->and($events[0][0])->toBe('id');   // no events in the fixture
    });

    it('exports xlsx that opens as a spreadsheet', function () {
        $r = $this->get("/api/v1/analytics/export?{$this->q}&type=sessions&format=xlsx", $this->owner)->assertOk();
        expect($r->headers->get('Content-Type'))->toContain('spreadsheetml');

        $file = tempnam(sys_get_temp_dir(), 'hv').'.xlsx';
        file_put_contents($file, $r->getContent());
        $sheet = IOFactory::load($file)->getActiveSheet();
        $values = $sheet->toArray();
        unlink($file);

        expect($values)->toHaveCount(6)->and($values[0][1])->toBe('table')->and($values[1][1])->toBe('T01')->and($values[1][2])->toBe('2026-11-15T07:40:00Z');
    });

    it('validates type and format and neutralizes spreadsheet formulas', function () {
        $this->getJson("/api/v1/analytics/export?{$this->q}&type=bogus&format=csv", $this->owner)->assertStatus(422);
        $this->getJson("/api/v1/analytics/export?{$this->q}&type=sessions&format=pdf", $this->owner)->assertStatus(422);
        $this->getJson("/api/v1/analytics/export?{$this->q}", $this->owner)->assertStatus(422);

        expect(AnalyticsExportController::cell('=HYPERLINK("x")'))->toBe("'=HYPERLINK(\"x\")")
            ->and(AnalyticsExportController::cell('@sum'))->toBe("'@sum")->and(AnalyticsExportController::cell('T01'))->toBe('T01')->and(AnalyticsExportController::cell(5))->toBe(5);
    });
});
