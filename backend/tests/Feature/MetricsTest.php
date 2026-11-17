<?php

// T50: Prometheus endpoint (docs/01 section 9).

use App\Jobs\ProcessObservationsBatch;
use App\Models\EdgeDevice;
use App\Models\Organization;
use App\Models\Table;
use App\Models\Venue;
use App\Services\Tables\ObservationProcessor;
use App\Support\Metrics;
use App\Support\Tenant;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    Cache::flush();
    config(['hallvision.metrics_token' => 'metrics-test-token']);
});

it('does not exist without a configured token and needs the bearer token', function () {
    config(['hallvision.metrics_token' => null]);
    $this->get('/metrics')->assertNotFound();

    config(['hallvision.metrics_token' => 'metrics-test-token']);
    $this->get('/metrics')->assertStatus(401);
    $this->get('/metrics', ['Authorization' => 'Bearer wrong'])->assertStatus(401);
    $this->get('/metrics', ['Authorization' => 'Bearer metrics-test-token'])->assertOk()
        ->assertHeader('Content-Type', 'text/plain; version=0.0.4; charset=utf-8');
});

it('exposes devices, tables, queues and alerts across all organizations', function () {
    foreach ([1, 2] as $n) {
        $org = Organization::factory()->create(['status' => 'active']);
        $venue = Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $org->id]));
        Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id, 'status' => 'online']));
        Tenant::withoutScope(fn () => Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id, 'status' => 'waiting']));
    }

    $body = $this->get('/metrics', ['Authorization' => 'Bearer metrics-test-token'])->assertOk()->getContent();

    expect($body)
        ->toContain('hv_edge_devices{status="online"} 2')
        ->toContain('hv_edge_devices{status="offline"} 0')
        ->toContain('hv_tables{status="waiting"} 2')
        ->toContain('hv_queue_size{queue="observations"}')
        ->toContain('hv_alerts_last_hour{kind="alert"} 0')
        ->toContain('# TYPE hv_observation_latency_seconds histogram');
});

it('keeps a cumulative histogram of observation latency', function () {
    Metrics::observeObservationLatency([0.2, 0.9, 2.5, 120.0]);
    Metrics::observeObservationLatency([1.5]);

    $body = $this->get('/metrics', ['Authorization' => 'Bearer metrics-test-token'])->assertOk()->getContent();

    expect($body)
        ->toContain('hv_observation_latency_seconds_bucket{le="0.25"} 1')
        ->toContain('hv_observation_latency_seconds_bucket{le="1"} 2')
        ->toContain('hv_observation_latency_seconds_bucket{le="2"} 3')
        ->toContain('hv_observation_latency_seconds_bucket{le="3"} 4')
        ->toContain('hv_observation_latency_seconds_bucket{le="60"} 4')
        ->toContain('hv_observation_latency_seconds_bucket{le="+Inf"} 5')
        ->toContain('hv_observation_latency_seconds_sum 125.1')
        ->toContain('hv_observation_latency_seconds_count 5');
});

it('records latency when a batch of observations is processed', function () {
    $org = Organization::factory()->create(['status' => 'active']);
    $venue = Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $org->id]));
    $table = Tenant::withoutScope(fn () => Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]));

    (new ProcessObservationsBatch([[
        'uuid' => '0b0c1d2e-0000-4000-8000-000000000001', 'camera_id' => 1, 'table_id' => $table->id,
        'occurred_at' => now()->subSeconds(2)->toIso8601ZuluString(), 'people_count' => 2, 'staff_count' => 0,
        'tableware' => false, 'confidence' => 0.9, 'occluded' => false,
    ]]))->handle(app(ObservationProcessor::class));

    expect(Metrics::observationLatency()['count'])->toBe(1)
        ->and(Metrics::observationLatency()['sum'])->toBeGreaterThanOrEqual(2.0);
});

it('accumulates the latency counters on the database cache store (single upsert per batch)', function () {
    config(['cache.default' => 'database']);
    Cache::purge('database');
    Cache::flush();

    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });

    Metrics::observeObservationLatency([0.2, 0.9, 2.5, 120.0]);
    expect($queries)->toBe(1);
    Metrics::observeObservationLatency([1.5, 0.0]);
    Metrics::observeObservationLatency([]);

    $latency = Metrics::observationLatency();
    expect($latency['count'])->toBe(6)
        ->and($latency['sum'])->toBe(125.1)
        ->and($latency['buckets'][0])->toBe(2)   // le 0.25: 0.2 and 0.0
        ->and($latency['buckets'][2])->toBe(3)   // le 1: + 0.9
        ->and($latency['buckets'][3])->toBe(4)   // le 2: + 1.5
        ->and($latency['buckets'][4])->toBe(5);  // le 3: + 2.5; 120 s only in +Inf
});
