<?php

use App\Enums\EventSource;
use App\Enums\EventType;
use App\Enums\Role;
use App\Models\Camera;
use App\Models\CameraArea;
use App\Models\EdgeDevice;
use App\Models\FlowCount;
use App\Models\Membership;
use App\Models\MetricsDaily;
use App\Models\MetricsHourly;
use App\Models\Notification;
use App\Models\TableEvent;
use App\Models\TableSession;
use App\Models\User;
use App\Models\Venue;
use App\Models\WaiterMetricsDaily;
use App\Models\Zone;
use App\Services\Analytics\RollupService;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Support\AnalyticsFixture as Fx;

/** Metrics row of the local hour (zone 0 = whole venue). */
function ruHour(int $venueId, string $hm, int $zone = 0, string $date = Fx::DATE): ?MetricsHourly
{
    return MetricsHourly::withoutGlobalScopes()->where('venue_id', $venueId)->where('zone_id', $zone)
        ->where('bucket_start', Fx::local($hm, $date)->format('Y-m-d H:i:s'))->first();
}

function ruDay(int $venueId, int $zone = 0, string $date = Fx::DATE): ?MetricsDaily
{
    return MetricsDaily::withoutGlobalScopes()->where('venue_id', $venueId)->where('zone_id', $zone)->where('bucket_date', $date)->first();
}

describe('RollupService on the reference fixture (docs/08 section 5)', function () {
    beforeEach(function () {
        $this->travelTo(CarbonImmutable::parse('2026-11-16T10:00:00Z')); // the whole 2026-11-15 has elapsed
        $this->fx = Fx::build();
    });

    it('computes the 13:00 hour exactly as the reference table', function () {
        app(RollupService::class)->day($this->fx['venue'], Fx::DATE);

        $row = ruHour($this->fx['venue']->id, '13:00');
        expect($row)->not->toBeNull()
            ->and($row->occupied_tables_avg)->toBe(3.25)   // (40+60+40+40+15) stol-min / 60
            ->and($row->occupancy_avg)->toBe(0.325)
            ->and($row->sessions_started)->toBe(4)          // S2..S5
            ->and($row->sessions_closed)->toBe(3)           // S1 13:45, S3 13:55, S5 13:50
            ->and($row->wait_avg_sec)->toBe(225)
            ->and($row->wait_p90_sec)->toBe(435)            // percentile_cont(0.9) of 30, 60, 330, 480
            ->and($row->wait_exceeded_count)->toBe(2)
            ->and($row->turnover_avg_sec)->toBe(300)
            ->and($row->cleaning_avg_sec)->toBe(300)
            ->and($row->guests_in)->toBe(8)                 // no entrance line: guests_peak of the 4 started sessions
            ->and($row->guests_present_max)->toBe(10)       // five tables with 2 guests at 13:30..13:39
            ->and($row->queue_max)->toBeNull()
            ->and($row->false_alarm_count)->toBe(0)
            ->and($row->bucket_start->toIso8601ZuluString())->toBe('2026-11-15T08:00:00Z');
    });

    it('computes the neighbouring hours from the same sessions', function () {
        app(RollupService::class)->day($this->fx['venue'], Fx::DATE);
        $id = $this->fx['venue']->id;

        $h12 = ruHour($id, '12:00');
        expect($h12->occupied_tables_avg)->toBe(0.33)->and($h12->occupancy_avg)->toBe(0.0333)
            ->and($h12->sessions_started)->toBe(1)->and($h12->sessions_closed)->toBe(0)->and($h12->wait_avg_sec)->toBe(120);

        $h14 = ruHour($id, '14:00');
        expect($h14->occupied_tables_avg)->toBe(0.33)    // only S4 until 14:20
            ->and($h14->sessions_started)->toBe(0)->and($h14->sessions_closed)->toBe(2)->and($h14->wait_avg_sec)->toBeNull();
    });

    it('computes the day: only working hours are in the denominator', function () {
        app(RollupService::class)->day($this->fx['venue'], Fx::DATE);

        $day = ruDay($this->fx['venue']->id);
        // 235 stol-min over 780 open minutes (10:00-23:00) and 10 tables
        expect($day->occupied_tables_avg)->toBe(0.3)->and($day->occupancy_avg)->toBe(0.0301)
            ->and($day->sessions_started)->toBe(5)->and($day->sessions_closed)->toBe(5)
            ->and($day->wait_avg_sec)->toBe(204)->and($day->wait_p90_sec)->toBe(420)->and($day->wait_exceeded_count)->toBe(2)
            ->and($day->turnover_avg_sec)->toBe(300)->and($day->cleaning_avg_sec)->toBe(300)
            ->and($day->bucket_date->toDateString())->toBe(Fx::DATE);
    });

    it('is idempotent and rebuild replaces the rows', function () {
        $rollup = app(RollupService::class);
        $rollup->day($this->fx['venue'], Fx::DATE);
        $before = [MetricsHourly::withoutGlobalScopes()->count(), MetricsDaily::withoutGlobalScopes()->count(), ruHour($this->fx['venue']->id, '13:00')->wait_p90_sec];
        $rollup->day($this->fx['venue'], Fx::DATE);
        $rollup->rebuild($this->fx['venue'], Fx::DATE, Fx::DATE);

        expect([MetricsHourly::withoutGlobalScopes()->count(), MetricsDaily::withoutGlobalScopes()->count(), ruHour($this->fx['venue']->id, '13:00')->wait_p90_sec])->toBe($before);
    });

    it('skips closed hours without activity and excludes closed minutes from the denominator', function () {
        app(RollupService::class)->day($this->fx['venue'], Fx::DATE);
        $id = $this->fx['venue']->id;

        // open 10:00-23:00: 13 hourly rows for the whole venue (23:00 and the night have no minutes and no sessions)
        expect(MetricsHourly::withoutGlobalScopes()->where('venue_id', $id)->where('zone_id', 0)->count())->toBe(13)
            ->and(ruHour($id, '03:00'))->toBeNull();

        // the venue opens at 13:30: only the last 30 minutes of the hour count
        $this->fx['venue']->forceFill(['working_hours' => array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], [['13:30', '23:00']])])->save();
        app(RollupService::class)->rebuild($this->fx['venue']->refresh(), Fx::DATE, Fx::DATE);

        $row = ruHour($id, '13:00');
        // 13:30..13:59: S1 until 13:40 (10), S2 30, S3 until 13:50 (20), S4 30, S5 until 13:45 (15) = 105 -> 3.5
        expect($row->occupied_tables_avg)->toBe(3.5)->and($row->occupancy_avg)->toBe(0.35)
            ->and($row->sessions_started)->toBe(4);   // sessions are counted whenever they happen
        expect(ruHour($id, '12:00'))->not->toBeNull()   // S1 started at 12:40: activity keeps the row
            ->and(ruHour($id, '12:00')->occupancy_avg)->toBe(0.0)
            ->and(ruHour($id, '11:00'))->toBeNull();
    });

    it('does not count a table in unknown in the denominator', function () {
        $id = $this->fx['venue']->id;
        $t10 = $this->fx['tables']['T10'];
        foreach ([[EventType::TableUnknown, '12:50'], [EventType::TableRecovered, '14:10']] as [$type, $hm]) {
            Tenant::withoutScope(fn () => TableEvent::create([
                'uuid' => (string) Str::uuid(), 'organization_id' => $this->fx['org']->id, 'venue_id' => $id, 'table_id' => $t10->id,
                'type' => $type, 'source' => EventSource::System, 'occurred_at' => Fx::local($hm), 'payload' => [],
            ]));
        }
        app(RollupService::class)->day($this->fx['venue'], Fx::DATE);

        // 195 stol-min / 60 = 3.25 occupied tables out of 9 known ones
        $row = ruHour($id, '13:00');
        expect($row->occupied_tables_avg)->toBe(3.25)->and($row->occupancy_avg)->toBe(0.3611);
    });

    it('rolls up zones separately and the open part of the current hour only', function () {
        $id = $this->fx['venue']->id;
        $zone = Tenant::withoutScope(fn () => Zone::factory()->create(['venue_id' => $id]));
        foreach (['T01', 'T02'] as $n) {
            $this->fx['tables'][$n]->forceFill(['zone_id' => $zone->id])->save();
        }
        app(RollupService::class)->day($this->fx['venue'], Fx::DATE);

        // T01 (40 min) and T02 (60 min) out of 2 tables
        $row = ruHour($id, '13:00', $zone->id);
        expect($row->occupied_tables_avg)->toBe(1.67)->and($row->occupancy_avg)->toBe(0.8333)
            ->and($row->sessions_started)->toBe(1)->and($row->wait_avg_sec)->toBe(330)->and($row->wait_exceeded_count)->toBe(1);

        // "now" is 13:30 local: the hour is only half elapsed
        $this->travelTo(Fx::local('13:30'));
        app(RollupService::class)->hourly($this->fx['venue'], Fx::local('13:00'), Fx::local('14:00'));
        // 13:00..13:29: S1 30, S2 30, S3 20, S4 10 = 90 stol-min / 30 = 3.0
        expect(ruHour($id, '13:00')->occupied_tables_avg)->toBe(3.0)->and(ruHour($id, '13:00')->occupancy_avg)->toBe(0.3);
    });

    it('takes guests_in and queue_max from the flow when an entrance line exists', function () {
        $venue = $this->fx['venue'];
        $device = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $venue->organization_id]));
        $camera = Tenant::withoutScope(fn () => Camera::factory()->create(['edge_device_id' => $device->id, 'venue_id' => $venue->id, 'organization_id' => $venue->organization_id]));
        $line = Tenant::withoutScope(fn () => CameraArea::create(['organization_id' => $venue->organization_id, 'camera_id' => $camera->id, 'type' => 'entrance_line', 'name' => 'door', 'geometry' => ['p1' => [0.1, 0.9], 'p2' => [0.4, 0.9], 'in_side' => 'left']]));
        $queue = Tenant::withoutScope(fn () => CameraArea::create(['organization_id' => $venue->organization_id, 'camera_id' => $camera->id, 'type' => 'queue_area', 'name' => 'queue', 'geometry' => ['polygon' => [[0.1, 0.1], [0.5, 0.1], [0.5, 0.5]]]]));
        $put = fn ($area, string $hm, array $v) => Tenant::withoutScope(fn () => FlowCount::create(['organization_id' => $venue->organization_id, 'venue_id' => $venue->id, 'camera_id' => $camera->id, 'area_id' => $area->id, 'bucket_start' => Fx::local($hm)] + $v));
        $put($line, '13:05', ['in_count' => 3, 'out_count' => 1]);
        $put($line, '13:40', ['in_count' => 4, 'out_count' => 0]);
        $put($line, '14:01', ['in_count' => 9, 'out_count' => 0]);   // next hour
        $put($queue, '13:20', ['in_count' => 0, 'out_count' => 0, 'queue_avg' => 2.5, 'queue_max' => 5]);
        $put($queue, '13:50', ['in_count' => 0, 'out_count' => 0, 'queue_avg' => 1.0, 'queue_max' => 3]);

        app(RollupService::class)->day($venue, Fx::DATE);

        $row = ruHour($venue->id, '13:00');
        expect($row->guests_in)->toBe(7)->and($row->queue_max)->toBe(5)
            ->and(ruHour($venue->id, '14:00')->guests_in)->toBe(9);
    });
});

describe('waiter_metrics_daily', function () {
    it('counts alerts, reactions and served sessions of waiters only', function () {
        $this->travelTo(CarbonImmutable::parse('2026-11-16T10:00:00Z'));
        $fx = Fx::build();
        $org = $fx['org'];
        $venue = $fx['venue'];
        $mk = fn (Role $role) => tap(User::factory()->create(), fn ($u) => Membership::factory()->create(['user_id' => $u->id, 'organization_id' => $org->id, 'role' => $role, 'venue_id' => $role === Role::Owner ? null : $venue->id]));
        $w1 = $mk(Role::Waiter);
        $w2 = $mk(Role::Waiter);
        $manager = $mk(Role::Manager);

        $note = fn (User $u, array $a) => Tenant::withoutScope(fn () => Notification::create($a + [
            'organization_id' => $org->id, 'venue_id' => $venue->id, 'user_id' => $u->id, 'table_id' => $fx['tables']['T02']->id,
            'type' => 'wait_exceeded', 'title' => 't', 'body' => 'b', 'data' => ['kind' => 'alert'], 'channel' => 'fcm', 'status' => 'sent',
            'repeat_no' => 0, 'created_at' => Fx::local('13:10'), 'updated_at' => Fx::local('13:10'),
        ]));
        $note($w1, ['ack_action' => 'accepted', 'response_seconds' => 30, 'acknowledged_at' => Fx::local('13:10')->addSeconds(30)]);
        $note($w1, ['ack_action' => 'accepted', 'response_seconds' => 90, 'status' => 'delivered']);
        $note($w1, ['ack_action' => 'on_my_way', 'response_seconds' => 60]);
        $note($w1, ['ack_action' => 'false_alarm']);
        $note($w1, ['repeat_no' => 1]);                                         // a repeat is not a new alert
        $note($w1, ['status' => 'suppressed', 'error' => 'quiet']);             // never delivered
        $note($w1, ['created_at' => Fx::local('13:10', '2026-11-14')]);         // another day
        $note($manager, ['data' => ['kind' => 'escalation']]);                  // not a waiter
        // two sessions served by w1 on that day
        Tenant::withoutScope(fn () => $fx['sessions'][1]->forceFill(['waiter_user_id' => $w1->id])->save());
        Tenant::withoutScope(fn () => $fx['sessions'][2]->forceFill(['waiter_user_id' => $w1->id])->save());

        app(RollupService::class)->day($venue, Fx::DATE);

        $rows = WaiterMetricsDaily::withoutGlobalScopes()->where('venue_id', $venue->id)->get();
        expect($rows)->toHaveCount(1);
        $r = $rows->first();
        expect($r->user_id)->toBe($w1->id)->and($r->alerts_received)->toBe(4)->and($r->alerts_accepted)->toBe(2)
            ->and($r->response_avg_sec)->toBe(60)->and($r->response_p90_sec)->toBe(84)
            ->and($r->sessions_served)->toBe(2)->and($r->false_alarms)->toBe(1)
            ->and($r->bucket_date->toDateString())->toBe(Fx::DATE)
            ->and($w2->id)->not->toBe($r->user_id);
    });
});

describe('rollup commands', function () {
    beforeEach(function () {
        $this->fx = Fx::build();
    });

    it('rollup:hourly recalculates the previous and the current hour', function () {
        $this->travelTo(CarbonImmutable::parse('2026-11-15T09:30:00Z')); // 14:30 local
        Artisan::call('rollup:hourly');

        $row = ruHour($this->fx['venue']->id, '13:00');   // the previous UTC hour 08:00Z
        expect($row->occupied_tables_avg)->toBe(3.25)->and($row->wait_p90_sec)->toBe(435);
        expect(ruHour($this->fx['venue']->id, '14:00'))->not->toBeNull()->and(ruHour($this->fx['venue']->id, '12:00'))->toBeNull();
    });

    it('rollup:daily --date and rollup:rebuild fill the daily rows', function () {
        $this->travelTo(CarbonImmutable::parse('2026-11-16T10:00:00Z'));
        expect(Artisan::call('rollup:daily', ['--date' => Fx::DATE]))->toBe(0);
        expect(ruDay($this->fx['venue']->id)->sessions_started)->toBe(5);

        MetricsDaily::withoutGlobalScopes()->delete();
        MetricsHourly::withoutGlobalScopes()->delete();
        expect(Artisan::call('rollup:rebuild', ['--venue' => $this->fx['venue']->id, '--from' => '2026-11-14', '--to' => '2026-11-15']))->toBe(0);
        expect(ruDay($this->fx['venue']->id)->sessions_started)->toBe(5)->and(ruDay($this->fx['venue']->id, 0, '2026-11-14'))->not->toBeNull();

        expect(Artisan::call('rollup:rebuild', ['--from' => 'x']))->toBe(1);
        expect(Artisan::call('rollup:rebuild', ['--from' => '2026-11-15', '--to' => '2026-11-14']))->toBe(1);
    });

    it('does not mix organizations', function () {
        $this->travelTo(CarbonImmutable::parse('2026-11-16T10:00:00Z'));
        $other = Fx::build();
        Artisan::call('rollup:rebuild', ['--from' => Fx::DATE, '--to' => Fx::DATE]);

        $a = ruHour($this->fx['venue']->id, '13:00');
        $b = ruHour($other['venue']->id, '13:00');
        expect($a->organization_id)->toBe($this->fx['org']->id)->and($b->organization_id)->toBe($other['org']->id)
            ->and($a->occupied_tables_avg)->toBe(3.25)->and($b->occupied_tables_avg)->toBe(3.25);
    });
});

describe('demo:history', function () {
    it('generates plausible history for the venue and the rollups', function () {
        $this->travelTo(CarbonImmutable::parse('2026-11-16T10:00:00Z'));
        $fx = Fx::build();
        $venue = $fx['venue'];
        $device = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $venue->organization_id]));
        $camera = Tenant::withoutScope(fn () => Camera::factory()->create(['edge_device_id' => $device->id, 'venue_id' => $venue->id, 'organization_id' => $venue->organization_id]));
        foreach ([['entrance_line', ['p1' => [0.1, 0.9], 'p2' => [0.4, 0.9], 'in_side' => 'left']], ['queue_area', ['polygon' => [[0.1, 0.1], [0.5, 0.1], [0.5, 0.5]]]]] as [$type, $geo]) {
            Tenant::withoutScope(fn () => CameraArea::create(['organization_id' => $venue->organization_id, 'camera_id' => $camera->id, 'type' => $type, 'name' => $type, 'geometry' => $geo]));
        }
        // the 5 reference sessions are real data (no demo flag) and must survive
        $real = TableSession::withoutGlobalScopes()->count();

        expect(Artisan::call('demo:history', ['--days' => 3, '--venue' => $venue->id]))->toBe(0);

        $demo = TableSession::withoutGlobalScopes()->where('flags->demo', true);
        $perDay = $demo->clone()->get()->groupBy(fn ($s) => $s->seated_at->setTimezone('Asia/Almaty')->toDateString());
        expect($perDay->keys()->sort()->values()->all())->toBe(['2026-11-13', '2026-11-14', '2026-11-15'])
            ->and($perDay->every(fn ($g) => $g->count() >= 40))->toBeTrue()   // 10 tables are the capacity limit
            ->and($demo->clone()->whereBetween('wait_seconds', [60, 540])->count())->toBe($demo->clone()->count());
        $exceeded = $demo->clone()->get()->filter(fn ($s) => ($s->flags['wait_exceeded'] ?? false))->count() / max(1, $demo->clone()->count());
        expect($exceeded)->toBeGreaterThan(0.04)->toBeLessThan(0.2);
        expect(TableSession::withoutGlobalScopes()->count())->toBeGreaterThan($real);
        // no table ever has two overlapping sessions
        foreach (TableSession::withoutGlobalScopes()->where('flags->demo', true)->orderBy('table_id')->orderBy('seated_at')->get()->groupBy('table_id') as $list) {
            $prev = null;
            foreach ($list as $s) {
                expect($prev === null || $s->seated_at->gte($prev->closed_at))->toBeTrue();
                $prev = $s;
            }
        }
        expect(MetricsDaily::withoutGlobalScopes()->where('venue_id', $venue->id)->where('zone_id', 0)->count())->toBeGreaterThanOrEqual(3)
            ->and(MetricsHourly::withoutGlobalScopes()->where('venue_id', $venue->id)->count())->toBeGreaterThan(30)
            ->and(FlowCount::withoutGlobalScopes()->where('venue_id', $venue->id)->count())->toBeGreaterThan(100);
        $busiest = MetricsHourly::withoutGlobalScopes()->where('venue_id', $venue->id)->where('zone_id', 0)->get()
            ->groupBy(fn ($r) => (int) $r->bucket_start->setTimezone('Asia/Almaty')->format('G'))
            ->map(fn ($g) => $g->avg('sessions_started'))->sortDesc()->keys()->take(3)->all();
        expect(array_intersect($busiest, [13, 19]))->not->toBe([]);

        // a second run with the same seed replaces the demo sessions instead of adding to them
        $count = TableSession::withoutGlobalScopes()->count();
        Artisan::call('demo:history', ['--days' => 3, '--venue' => $venue->id]);
        expect(TableSession::withoutGlobalScopes()->count())->toBe($count);
    });

    it('fails without tables or venue', function () {
        expect(Artisan::call('demo:history'))->toBe(1);
        $venue = Tenant::withoutScope(fn () => Venue::factory()->create());
        expect(Artisan::call('demo:history', ['--venue' => $venue->id]))->toBe(1);
    });
});
