<?php

namespace App\Console\Commands;

use App\Enums\OrganizationStatus;
use App\Enums\Role;
use App\Models\Camera;
use App\Models\EdgeDevice;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Table;
use App\Models\TableRoi;
use App\Models\User;
use App\Models\Venue;
use App\Services\Edge\DeviceActivation;
use App\Services\Venues\VenueProvisioner;
use App\Support\Tenant;
use Database\Seeders\PlanSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Load-test stand of docs/08 section 8 (T50): N organizations with one venue and one online edge device each,
 * C cameras per device and one table per camera. Writes the device tokens, table/camera ids and client credentials
 * to a JSON file that tools/load/*.js read. Never in production.
 *
 *   php artisan load:fixture --devices=50 --cameras=6 --out=../tools/load/fixture.json
 */
class LoadFixture extends Command
{
    protected $signature = 'load:fixture {--devices=50} {--cameras=6} {--tables-per-camera=1} {--out=../tools/load/fixture.json}';

    protected $description = 'Create the load-test organizations, devices, cameras and tables and write their tokens to a JSON file';

    public const PASSWORD = 'LoadTest12345';

    public function handle(VenueProvisioner $provisioner): int
    {
        if (app()->isProduction()) {
            $this->error('Refusing to create load-test data in production.');

            return self::FAILURE;
        }

        $this->callSilently('db:seed', ['--class' => PlanSeeder::class, '--force' => true]);
        $planId = Plan::query()->where('code', 'pro')->value('id');
        $devices = [];

        Tenant::withoutScope(function () use ($provisioner, $planId, &$devices): void {
            for ($d = 1; $d <= (int) $this->option('devices'); $d++) {
                $slug = sprintf('load-%03d', $d);
                $org = Organization::query()->firstOrNew(['slug' => $slug]);
                $org->forceFill(['name' => "Load {$d}", 'status' => OrganizationStatus::Active, 'plan_id' => $planId, 'settings' => ['timezone' => 'UTC']])->save();

                $venue = Venue::query()->where('organization_id', $org->id)->first() ?? $provisioner->create([
                    'organization_id' => $org->id, 'name' => "Load venue {$d}", 'city' => 'Load', 'country' => 'KZ', 'timezone' => 'UTC', 'locale' => 'en',
                ]);
                $venue->forceFill(['working_hours' => array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], [['00:00', '23:59']])])->save();

                $user = User::query()->firstOrNew(['email' => "{$slug}@load.test"]);
                $user->forceFill(['name' => "Load owner {$d}", 'password' => self::PASSWORD, 'two_factor_confirmed_at' => null])->save();
                Membership::query()->firstOrCreate(['user_id' => $user->id, 'organization_id' => $org->id, 'role' => Role::Owner->value, 'venue_id' => null]);

                $device = EdgeDevice::query()->firstOrNew(['venue_id' => $venue->id, 'name' => "load-edge-{$d}"]);
                $device->forceFill(['organization_id' => $org->id, 'status' => 'online', 'last_heartbeat_at' => now(), 'config_version' => 1, 'metrics' => []])->save();
                $token = 'hv_'.$device->id.'_'.Str::random(40);
                $device->forceFill(['token_hash' => DeviceActivation::hash($token)])->save();

                $cameras = [];
                for ($c = 1; $c <= (int) $this->option('cameras'); $c++) {
                    $camera = Camera::query()->updateOrCreate(['edge_device_id' => $device->id, 'name' => "Cam {$c}"], [
                        'organization_id' => $org->id, 'venue_id' => $venue->id, 'source_type' => 'file', 'file_path' => '/data/load.mp4', 'fps_target' => 3,
                    ]);
                    $tableIds = [];
                    for ($t = 1; $t <= (int) $this->option('tables-per-camera'); $t++) {
                        $table = Table::query()->updateOrCreate(['venue_id' => $venue->id, 'number' => "C{$c}T{$t}"], [
                            'organization_id' => $org->id, 'seats' => 4, 'kind' => 'table', 'is_active' => true,
                            'layout' => ['x' => 140 * $c, 'y' => 120 * $t, 'w' => 120, 'h' => 100, 'rotation' => 0],
                        ]);
                        $x0 = 0.05 + ($t - 1) * 0.2;
                        TableRoi::query()->updateOrCreate(['camera_id' => $camera->id, 'table_id' => $table->id, 'is_active' => true], [
                            'organization_id' => $org->id, 'polygon' => [[$x0, 0.3], [$x0 + 0.15, 0.3], [$x0 + 0.15, 0.6], [$x0, 0.6]],
                        ]);
                        $tableIds[] = $table->id;
                    }
                    $cameras[] = ['id' => $camera->id, 'table_ids' => $tableIds];
                }

                $devices[] = [
                    'organization_id' => $org->id, 'venue_id' => $venue->id, 'device_id' => $device->id, 'token' => $token,
                    // client token issued directly: 50 logins from one load generator would hit the auth limit (30/min per IP)
                    'login' => $user->email, 'password' => self::PASSWORD, 'client_token' => $user->createToken('load')->plainTextToken, 'cameras' => $cameras,
                ];
            }
        });

        $out = (string) $this->option('out');
        $path = str_starts_with($out, '/') || preg_match('/^[A-Za-z]:/', $out) ? $out : base_path($out);
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, json_encode(['devices' => $devices], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->info(sprintf('%d device(s), %d camera(s) each -> %s', count($devices), (int) $this->option('cameras'), $path));

        return self::SUCCESS;
    }
}
