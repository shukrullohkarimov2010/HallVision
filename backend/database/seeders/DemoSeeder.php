<?php

namespace Database\Seeders;

use App\Enums\OrganizationStatus;
use App\Enums\Role;
use App\Models\Camera;
use App\Models\CameraArea;
use App\Models\EdgeDevice;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Shift;
use App\Models\StaffAssignment;
use App\Models\Table;
use App\Models\TableRoi;
use App\Models\User;
use App\Models\Venue;
use App\Models\Zone;
use App\Services\Edge\DeviceActivation;
use App\Services\Venues\VenueProvisioner;
use App\Support\Tenant;
use Illuminate\Database\Seeder;

/**
 * Demo data of docs/08 section 2 (`make seed-demo`). Idempotent: running it again updates the same records.
 * Every demo user has the password `Password123!`. History is generated separately by `demo:history`.
 */
class DemoSeeder extends Seeder
{
    public const PASSWORD = 'Password123!';

    /** Fixed device token of the demo box; the edge guard accepts it only in APP_ENV=local (see DeviceActivation). */
    public const DEMO_DEVICE_TOKEN = DeviceActivation::DEMO_TOKEN;

    /** number, zone, seats, kind, layout x/y on the 1000x1000 plan */
    private const TABLES = [
        ['T01', 'hall', 2, 'table', 80, 120], ['T02', 'hall', 4, 'table', 260, 120], ['T03', 'hall', 4, 'table', 440, 120], ['T04', 'hall', 4, 'table', 620, 120],
        ['T05', 'hall', 6, 'table', 80, 340], ['T06', 'hall', 2, 'table', 260, 340], ['T07', 'hall', 4, 'table', 440, 340], ['T08', 'hall', 4, 'table', 620, 340],
        ['T09', 'terrace', 4, 'table', 120, 640], ['T10', 'terrace', 4, 'table', 320, 640],
        ['B1', 'bar', 2, 'bar', 820, 160], ['B2', 'bar', 2, 'bar', 820, 300],
    ];

    public function run(): void
    {
        $this->call(PlanSeeder::class);

        Tenant::withoutScope(function (): void {
            $admin = $this->user('admin@hallvision.test', 'Super Admin');
            $admin->forceFill(['is_super_admin' => true])->save();

            $org = Organization::query()->firstOrNew(['slug' => 'demo-cafe']);
            $org->forceFill([
                'name' => 'Demo Cafe',
                'status' => OrganizationStatus::Active,
                'plan_id' => Plan::query()->where('code', 'pro')->value('id'),
                'settings' => ['country' => 'KZ', 'timezone' => 'Asia/Almaty'],
            ])->save();

            $venue = Venue::query()->where('organization_id', $org->id)->where('name', 'Demo Cafe Almaty')->first()
                ?? app(VenueProvisioner::class)->create([
                    'organization_id' => $org->id,
                    'name' => 'Demo Cafe Almaty',
                    'address' => 'пр. Абая, 1',
                    'city' => 'Almaty',
                    'country' => 'KZ',
                    'timezone' => 'Asia/Almaty',
                    'locale' => 'ru',
                ]);
            $daily = [['10:00', '23:00']];
            $venue->forceFill(['working_hours' => array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], $daily)])->save();

            $users = [];
            foreach ([
                ['owner@demo.test', 'Демо Владелец', Role::Owner],
                ['manager@demo.test', 'Демо Управляющий', Role::Manager],
                ['host@demo.test', 'Демо Хост', Role::Host],
                ['waiter1@demo.test', 'Официант Айдар', Role::Waiter],
                ['waiter2@demo.test', 'Официант Мадина', Role::Waiter],
                ['installer@demo.test', 'Демо Монтажник', Role::Installer],
            ] as [$email, $name, $role]) {
                $user = $this->user($email, $name);
                Membership::query()->firstOrCreate([
                    'user_id' => $user->id, 'organization_id' => $org->id, 'role' => $role->value,
                    'venue_id' => $role === Role::Owner ? null : $venue->id,
                ]);
                $users[$email] = $user;
            }

            $zones = [];
            foreach ([['hall', 'Зал', 1], ['terrace', 'Терраса', 2], ['bar', 'Бар', 3]] as [$type, $name, $sort]) {
                $zones[$type] = Zone::query()->firstOrCreate(['venue_id' => $venue->id, 'name' => $name], ['organization_id' => $org->id, 'type' => $type, 'sort' => $sort]);
            }

            $device = EdgeDevice::query()->firstOrNew(['venue_id' => $venue->id, 'name' => 'hv-edge-demo']);
            $device->forceFill([
                'organization_id' => $org->id,
                'status' => $device->exists ? $device->status : 'pending',
                'token_hash' => DeviceActivation::hash(self::DEMO_DEVICE_TOKEN),
                'activation_code_hash' => null,
                'activation_expires_at' => null,
                'config_version' => max(1, (int) $device->config_version),
                'metrics' => $device->metrics ?? ['hostname' => 'hv-edge-demo'],
            ])->save();

            $hall = $this->camera($device, $venue, 'Зал-1', '/data/demo/hall.mp4');
            $terrace = $this->camera($device, $venue, 'Терраса', '/data/demo/terrace.mp4');

            // Rectangular ROIs: hall and bar tables on the hall camera, terrace tables on the terrace camera.
            $grid = ['T01' => [0, 0], 'T02' => [1, 0], 'T03' => [2, 0], 'T04' => [3, 0], 'T05' => [0, 1], 'T06' => [1, 1], 'T07' => [2, 1], 'T08' => [3, 1], 'B1' => [4, 0], 'B2' => [4, 1], 'T09' => [0, 0], 'T10' => [1, 0]];
            foreach (self::TABLES as $row) {
                $table = $this->table($venue, $zones, $row);
                [$col, $line] = $grid[$table->number];
                $camera = $row[1] === 'terrace' ? $terrace : $hall;
                $x0 = 0.04 + $col * 0.19;
                $y0 = 0.30 + $line * 0.32;
                TableRoi::query()->updateOrCreate(
                    ['camera_id' => $camera->id, 'table_id' => $table->id, 'is_active' => true],
                    ['organization_id' => $org->id, 'polygon' => [[$x0, $y0], [$x0 + 0.16, $y0], [$x0 + 0.16, $y0 + 0.26], [$x0, $y0 + 0.26]]],
                );
            }
            CameraArea::query()->updateOrCreate(['camera_id' => $hall->id, 'type' => 'entrance_line'], [
                'organization_id' => $org->id, 'name' => 'Вход', 'geometry' => ['p1' => [0.05, 0.95], 'p2' => [0.35, 0.95], 'in_side' => 'left'],
            ]);
            CameraArea::query()->updateOrCreate(['camera_id' => $hall->id, 'type' => 'queue_area'], [
                'organization_id' => $org->id, 'name' => 'Очередь у входа', 'geometry' => ['polygon' => [[0.02, 0.05], [0.30, 0.05], [0.30, 0.25], [0.02, 0.25]]],
            ]);

            $this->shift($users['waiter1@demo.test'], $venue, $zones['hall']);
            $this->shift($users['waiter2@demo.test'], $venue, $zones['terrace']);
        });
    }

    private function user(string $email, string $name): User
    {
        $user = User::withTrashed()->firstOrNew(['email' => $email]);
        $user->forceFill(['name' => $name, 'password' => self::PASSWORD, 'locale' => 'ru'])->save();
        $user->restore();

        return $user;
    }

    /**
     * A demo table (kept if it exists; a new one starts free).
     *
     * @param  array<string, Zone>  $zones
     * @param  array{0: string, 1: string, 2: int, 3: string, 4: int, 5: int}  $row  number, zone, seats, kind, x, y
     */
    private function table(Venue $venue, array $zones, array $row): Table
    {
        [$number, $zone, $seats, $kind, $x, $y] = $row;
        $size = $kind === 'bar' ? ['w' => 60, 'h' => 60] : ['w' => 120, 'h' => 100];
        $table = Table::query()->updateOrCreate(['venue_id' => $venue->id, 'number' => $number], [
            'organization_id' => $venue->organization_id, 'zone_id' => $zones[$zone]->id, 'seats' => $seats, 'kind' => $kind, 'is_active' => true,
            'layout' => ['x' => $x, 'y' => $y] + $size + ['rotation' => 0],
        ]);
        if ($table->wasRecentlyCreated) {
            $table->forceFill(['status' => 'free', 'status_since' => now()])->save();
        }

        return $table;
    }

    private function camera(EdgeDevice $device, Venue $venue, string $name, string $path): Camera
    {
        return Camera::query()->updateOrCreate(['edge_device_id' => $device->id, 'name' => $name], [
            'organization_id' => $venue->organization_id, 'venue_id' => $venue->id,
            'source_type' => 'file', 'file_path' => $path, 'rtsp_url_encrypted' => null, 'fps_target' => 3,
        ]);
    }

    /** An active shift with one zone assignment (kept if it already runs). */
    private function shift(User $user, Venue $venue, Zone $zone): void
    {
        $shift = Shift::query()->where('venue_id', $venue->id)->where('user_id', $user->id)->whereNull('ended_at')->first()
            ?? Shift::query()->create(['organization_id' => $venue->organization_id, 'venue_id' => $venue->id, 'user_id' => $user->id, 'started_at' => now()]);
        StaffAssignment::query()->firstOrCreate(['shift_id' => $shift->id, 'user_id' => $user->id, 'zone_id' => $zone->id], ['organization_id' => $venue->organization_id]);
    }
}
