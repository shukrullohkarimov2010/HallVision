<?php

use App\Models\Camera;
use App\Models\CameraArea;
use App\Models\EdgeDevice;
use App\Models\Membership;
use App\Models\NotificationRule;
use App\Models\Organization;
use App\Models\Shift;
use App\Models\StaffAssignment;
use App\Models\Table;
use App\Models\TableRoi;
use App\Models\User;
use App\Models\Venue;
use App\Models\Zone;
use App\Services\Edge\DeviceActivation;
use App\Support\Tenant;
use Database\Seeders\DemoSeeder;

function demoCounts(): array
{
    return Tenant::withoutScope(fn () => [
        'orgs' => Organization::where('slug', 'demo-cafe')->count(),
        'venues' => Venue::where('name', 'Demo Cafe Almaty')->count(),
        'memberships' => Membership::count(),
        'zones' => Zone::count(),
        'tables' => Table::count(),
        'devices' => EdgeDevice::count(),
        'cameras' => Camera::count(),
        'rois' => TableRoi::where('is_active', true)->count(),
        'areas' => CameraArea::count(),
        'shifts' => Shift::whereNull('ended_at')->count(),
        'assignments' => StaffAssignment::count(),
        'rules' => NotificationRule::count(),
    ]);
}

it('creates the demo world of docs/08 section 2 and can run twice', function () {
    $this->seed(DemoSeeder::class);
    $first = demoCounts();

    expect($first)->toBe(['orgs' => 1, 'venues' => 1, 'memberships' => 6, 'zones' => 3, 'tables' => 12, 'devices' => 1, 'cameras' => 2,
        'rois' => 12, 'areas' => 2, 'shifts' => 2, 'assignments' => 2, 'rules' => 5]);

    $org = Organization::where('slug', 'demo-cafe')->firstOrFail();
    expect($org->status->value)->toBe('active')->and($org->plan->code)->toBe('pro');
    $venue = Tenant::withoutScope(fn () => Venue::where('name', 'Demo Cafe Almaty')->firstOrFail());
    expect($venue->timezone)->toBe('Asia/Almaty')->and($venue->working_hours['sun'])->toBe([['10:00', '23:00']]);
    expect(User::where('email', 'admin@hallvision.test')->value('is_super_admin'))->toBeTrue();
    $tables = Tenant::withoutScope(fn () => Table::orderBy('id')->get());
    expect($tables->pluck('number')->all())->toBe(['T01', 'T02', 'T03', 'T04', 'T05', 'T06', 'T07', 'T08', 'T09', 'T10', 'B1', 'B2'])
        ->and($tables->pluck('seats')->all())->toBe([2, 4, 4, 4, 6, 2, 4, 4, 4, 4, 2, 2])
        ->and($tables->firstWhere('number', 'B1')->kind)->toBe('bar');

    $this->seed(DemoSeeder::class);
    expect(demoCounts())->toBe($first);
});

it('lets every demo user log in with Password123!', function (string $email) {
    $this->seed(DemoSeeder::class);

    $this->postJson('/api/v1/auth/login', ['login' => $email, 'password' => DemoSeeder::PASSWORD])->assertOk();
})->with(['admin@hallvision.test', 'owner@demo.test', 'manager@demo.test', 'host@demo.test', 'waiter1@demo.test', 'waiter2@demo.test', 'installer@demo.test']);

it('accepts the fixed demo device token only on a local machine', function () {
    $this->seed(DemoSeeder::class);
    $headers = ['Authorization' => 'Bearer '.DeviceActivation::DEMO_TOKEN];

    $this->getJson('/api/edge/v1/config', $headers)->assertUnauthorized(); // APP_ENV=testing

    $this->app['env'] = 'local';
    $config = $this->getJson('/api/edge/v1/config', $headers)->assertOk()->json('data');
    expect($config['cameras'])->toHaveCount(2)->and(collect($config['cameras'])->sum(fn ($c) => count($c['rois'])))->toBe(12)
        ->and($config['cameras'][0]['source_type'])->toBe('file')->and($config['cameras'][0]['file_path'])->toBe('/data/demo/hall.mp4');
});
