<?php

use App\Models\Camera;
use App\Models\EdgeDevice;
use App\Models\FlowCount;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Table;
use App\Models\TableRoi;
use App\Models\TableSession;
use App\Models\User;
use App\Models\Venue;
use App\Models\Zone;
use App\Support\Tenant;
use Database\Seeders\PlanSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function indexColumns(string $table, string $index): array
{
    return collect(DB::select(
        'select column_name c from information_schema.statistics where table_schema = database() and table_name = ? and index_name = ? order by seq_in_index',
        [$table, $index],
    ))->pluck('c')->all();
}

function makeTable(): Table
{
    return Tenant::withoutScope(fn () => Table::factory()->create());
}

dataset('key indexes', [
    'table_events venue/time' => ['table_events', 'table_events_venue_occurred', ['venue_id', 'occurred_at']],
    'table_events table/time' => ['table_events', 'table_events_table_occurred', ['table_id', 'occurred_at']],
    'table_events type/time' => ['table_events', 'table_events_type_occurred', ['type', 'occurred_at']],
    'table_events uuid unique' => ['table_events', 'table_events_uuid_unique', ['uuid']],
    'table_sessions venue/seated' => ['table_sessions', 'table_sessions_venue_id_seated_at_index', ['venue_id', 'seated_at']],
    'table_sessions table/seated' => ['table_sessions', 'table_sessions_table_id_seated_at_index', ['table_id', 'seated_at']],
    'table_sessions one open' => ['table_sessions', 'table_sessions_one_open_per_table', ['open_table_id']],
    'notifications table/type' => ['notifications', 'notifications_table_type_created', ['table_id', 'type', 'created_at']],
    'notifications user' => ['notifications', 'notifications_user_created', ['user_id', 'created_at']],
    'metrics_hourly unique' => ['metrics_hourly', 'metrics_hourly_venue_id_zone_id_bucket_start_unique', ['venue_id', 'zone_id', 'bucket_start']],
    'metrics_daily unique' => ['metrics_daily', 'metrics_daily_venue_id_zone_id_bucket_date_unique', ['venue_id', 'zone_id', 'bucket_date']],
    'flow_counts bucket unique' => ['flow_counts', 'flow_counts_bucket_unique', ['camera_id', 'area_key', 'bucket_start']],
    'tables venue/status' => ['tables', 'tables_venue_id_status_index', ['venue_id', 'status']],
    'tables number per venue' => ['tables', 'tables_venue_number_active_unique', ['venue_id', 'number_active']],
    'edge_devices token unique' => ['edge_devices', 'edge_devices_token_hash_unique', ['token_hash']],
]);

it('has the key performance and uniqueness indexes', function (string $table, string $index, array $columns) {
    expect(indexColumns($table, $index))->toBe($columns);
})->with('key indexes');

it('allows only one open session per table', function () {
    $table = makeTable();
    $make = fn (array $extra = []) => TableSession::create([
        'organization_id' => $table->organization_id, 'venue_id' => $table->venue_id, 'table_id' => $table->id,
        'seated_at' => now(), ...$extra,
    ]);

    $first = Tenant::withoutScope(fn () => $make());
    expect(fn () => Tenant::withoutScope(fn () => $make()))->toThrow(QueryException::class);

    $first->forceFill(['closed_at' => now()])->save();
    expect(Tenant::withoutScope(fn () => $make())->exists)->toBeTrue();
});

it('enforces unique table numbers per venue but ignores soft-deleted tables', function () {
    $table = makeTable();
    $dupe = fn () => Tenant::withoutScope(fn () => Table::factory()->create([
        'venue_id' => $table->venue_id, 'organization_id' => $table->organization_id, 'number' => $table->number,
    ]));

    expect($dupe)->toThrow(QueryException::class);
    Tenant::withoutScope(fn () => $table->delete());
    expect($dupe()->exists)->toBeTrue();
});

it('enforces unique memberships including organization-wide ones (NULL venue)', function () {
    $user = User::factory()->create();
    $org = Organization::factory()->create();
    Membership::factory()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'role' => 'manager']);

    expect(fn () => Membership::factory()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'role' => 'manager']))
        ->toThrow(QueryException::class);
    // a different role is fine
    expect(Membership::factory()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'role' => 'host'])->exists)->toBeTrue();
});

it('allows the owner role only organization-wide', function () {
    $venue = Tenant::withoutScope(fn () => Venue::factory()->create());

    expect(fn () => Membership::factory()->create([
        'organization_id' => $venue->organization_id, 'venue_id' => $venue->id, 'role' => 'owner',
    ]))->toThrow(QueryException::class);
});

it('requires an email or a phone for users', function () {
    expect(fn () => User::query()->create(['name' => 'X', 'password' => 'Password123!']))->toThrow(QueryException::class);
    expect(User::query()->create(['name' => 'X', 'phone' => '+77001112233', 'password' => 'Password123!'])->exists)->toBeTrue();
});

it('rejects invalid enum values via CHECK constraints', function () {
    $venue = Tenant::withoutScope(fn () => Venue::factory()->create());

    expect(fn () => DB::table('tables')->insert([
        'organization_id' => $venue->organization_id, 'venue_id' => $venue->id, 'number' => 'T1',
        'status' => 'bogus', 'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('keeps one active ROI per camera and table', function () {
    $camera = Tenant::withoutScope(fn () => Camera::factory()->create());
    $table = Tenant::withoutScope(fn () => Table::factory()->create(['venue_id' => $camera->venue_id, 'organization_id' => $camera->organization_id]));
    $roi = fn (bool $active) => Tenant::withoutScope(fn () => TableRoi::create([
        'organization_id' => $camera->organization_id, 'camera_id' => $camera->id, 'table_id' => $table->id,
        'polygon' => [[0.1, 0.1], [0.3, 0.1], [0.3, 0.3]], 'is_active' => $active,
    ]));

    $roi(true);
    expect(fn () => $roi(true))->toThrow(QueryException::class);
    expect($roi(false)->exists)->toBeTrue(); // inactive history rows are allowed
});

it('upserts flow buckets per camera/area/minute with a nullable area', function () {
    $camera = Tenant::withoutScope(fn () => Camera::factory()->create());
    $row = fn () => Tenant::withoutScope(fn () => FlowCount::create([
        'organization_id' => $camera->organization_id, 'venue_id' => $camera->venue_id, 'camera_id' => $camera->id,
        'area_id' => null, 'bucket_start' => '2026-11-15 13:58:00', 'in_count' => 1,
    ]));

    $row();
    expect($row)->toThrow(QueryException::class);
});

it('scopes tenant models by the current organization', function () {
    [$a, $b] = [Organization::factory()->create(), Organization::factory()->create()];
    Tenant::withoutScope(function () use ($a, $b) {
        Venue::factory()->create(['organization_id' => $a->id, 'name' => 'A venue']);
        Venue::factory()->create(['organization_id' => $b->id, 'name' => 'B venue']);
    });

    // no tenant context -> nothing is visible
    expect(Venue::count())->toBe(0);

    Tenant::set($a->id);
    expect(Venue::pluck('name')->all())->toBe(['A venue']);

    // auto-fill organization_id on create
    $zone = Zone::create(['venue_id' => Venue::first()->id, 'name' => 'Hall', 'type' => 'hall']);
    expect($zone->organization_id)->toBe($a->id);

    Tenant::set($b->id);
    expect(Zone::count())->toBe(0)->and(Venue::pluck('name')->all())->toBe(['B venue']);
});

it('seeds plans with the documented limits', function () {
    $this->seed(PlanSeeder::class);

    $plans = DB::table('plans')->pluck('limits', 'code')->map(fn ($l) => json_decode($l, true));
    expect($plans['starter']['max_cameras'])->toBe(4)
        ->and($plans['pro']['ai_reports'])->toBeTrue()
        ->and($plans['network']['max_venues'])->toBeNull()
        ->and($plans['network']['api_access'])->toBeTrue();
});

it('creates edge devices through factories', function () {
    $same = Tenant::withoutScope(function () {
        $device = EdgeDevice::factory()->create();

        return $device->organization_id === $device->venue->organization_id;
    });
    expect($same)->toBeTrue();
});
