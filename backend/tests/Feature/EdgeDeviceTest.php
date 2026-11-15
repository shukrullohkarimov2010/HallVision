<?php

use App\Enums\EdgeDeviceStatus;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Camera;
use App\Models\EdgeDevice;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\User;
use App\Models\Venue;
use App\Services\Edge\DeviceActivation;
use App\Support\Tenant;
use Database\Seeders\PlanSeeder;
use Illuminate\Support\Facades\Route;

function edgeCtx(Role $role = Role::Owner, ?Organization $org = null, ?Venue $venue = null): array
{
    $org ??= Organization::factory()->create(['status' => 'active']);
    $venue ??= Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $org->id]));
    $user = User::factory()->create();
    Membership::factory()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'role' => $role, 'venue_id' => $role === Role::Owner ? null : $venue->id]);

    return [$org, $venue, ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Organization-Id' => (string) $org->id]];
}

/** Creates a device through the API and returns [device, plain code]. */
function newDevice($test, Venue $venue, array $headers, string $name = 'hv-edge-01'): array
{
    $res = $test->postJson("/api/v1/venues/{$venue->id}/edge-devices", ['name' => $name], $headers)->assertCreated();

    return [Tenant::withoutScope(fn () => EdgeDevice::findOrFail($res->json('data.id'))), $res->json('data.activation_code')];
}

function activate($test, string $code, array $extra = [])
{
    return $test->postJson('/api/edge/v1/activate', ['activation_code' => $code, 'hostname' => 'hv-edge-01', 'agent_version' => '1.0.0', 'capabilities' => ['gpu' => false]] + $extra);
}

function edgeBearer(string $token): array
{
    return ['Authorization' => 'Bearer '.$token];
}

beforeEach(function () {
    // Authenticated edge probe: it runs through the real `edge` middleware group.
    Route::middleware(['api', 'edge'])->prefix('api/edge/v1/_probe')->group(function () {
        Route::get('whoami', fn () => ['data' => ['device_id' => request()->user('edge')->id, 'organization_id' => Tenant::id()]]);
    });
});

describe('edge device CRUD', function () {
    it('creates a device and returns the one-time activation code', function () {
        [$org, $venue, $h] = edgeCtx();

        $res = $this->postJson("/api/v1/venues/{$venue->id}/edge-devices", ['name' => 'hv-edge-01'], $h)
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.activated', false)
            ->assertJsonPath('data.activation_pending', true)
            ->assertJsonPath('data.config_version', 1)
            ->assertJsonMissingPath('data.token_hash')
            ->assertJsonMissingPath('data.activation_code_hash');

        $code = $res->json('data.activation_code');
        expect($code)->toMatch('/^['.DeviceActivation::ALPHABET.']{8}$/')
            ->and($code)->not->toMatch('/[0O1IL]/')
            ->and($res->json('data.activation_expires_at'))->toMatch('/Z$/');

        $device = Tenant::withoutScope(fn () => EdgeDevice::find($res->json('data.id')));
        expect($device->activation_code_hash)->toBe(hash('sha256', $code))
            ->and($device->activation_expires_at->between(now()->addHours(23), now()->addHours(25)))->toBeTrue();
        expect(AuditLog::withoutGlobalScopes()->where('action', 'edge_device.created')->where('organization_id', $org->id)->exists())->toBeTrue();

        // The code is never readable again.
        $this->getJson('/api/v1/edge-devices/'.$device->id, $h)->assertOk()->assertJsonMissingPath('data.activation_code');
        $this->getJson("/api/v1/venues/{$venue->id}/edge-devices", $h)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonMissingPath('data.0.activation_code');
    });

    it('generates codes only from the unambiguous alphabet', function () {
        $seen = '';
        for ($i = 0; $i < 300; $i++) {
            $seen .= DeviceActivation::generateCode();
        }

        expect(strlen($seen))->toBe(2400)->and($seen)->not->toMatch('/[0O1IL]/')->and($seen)->toMatch('/^['.DeviceActivation::ALPHABET.']+$/')
            ->and(strlen(DeviceActivation::ALPHABET))->toBe(31);
    });

    it('validates the name', function () {
        [, $venue, $h] = edgeCtx();

        $this->postJson("/api/v1/venues/{$venue->id}/edge-devices", [], $h)->assertStatus(422)->assertJsonValidationErrorFor('name', 'error.details');
        $this->postJson("/api/v1/venues/{$venue->id}/edge-devices", ['name' => str_repeat('a', 121)], $h)->assertStatus(422);
    });

    it('renames, disables and re-enables a device with audit', function () {
        [$org, $venue, $h] = edgeCtx();
        [$device] = newDevice($this, $venue, $h);

        $this->patchJson("/api/v1/edge-devices/{$device->id}", ['name' => 'Kitchen box'], $h)->assertOk()->assertJsonPath('data.name', 'Kitchen box');
        $this->patchJson("/api/v1/edge-devices/{$device->id}", ['status' => 'disabled'], $h)->assertOk()->assertJsonPath('data.status', 'disabled');
        $this->patchJson("/api/v1/edge-devices/{$device->id}", ['status' => 'enabled'], $h)->assertOk()->assertJsonPath('data.status', 'pending'); // never activated
        $this->patchJson("/api/v1/edge-devices/{$device->id}", ['status' => 'bogus'], $h)->assertStatus(422);

        $log = AuditLog::withoutGlobalScopes()->where('action', 'edge_device.updated')->where('organization_id', $org->id)->orderBy('id')->first();
        expect($log->before)->toBe(['name' => 'hv-edge-01'])->and($log->after)->toBe(['name' => 'Kitchen box']);
    });

    it('re-enables an activated device as offline until its next heartbeat', function () {
        [, $venue, $h] = edgeCtx();
        [$device, $code] = newDevice($this, $venue, $h);
        activate($this, $code)->assertOk();

        $this->patchJson("/api/v1/edge-devices/{$device->id}", ['status' => 'disabled'], $h)->assertOk();
        $this->patchJson("/api/v1/edge-devices/{$device->id}", ['status' => 'enabled'], $h)->assertOk()->assertJsonPath('data.status', 'offline');
    });

    it('deletes a device without cameras and refuses one with cameras', function () {
        [, $venue, $h] = edgeCtx();
        [$free] = newDevice($this, $venue, $h, 'free');
        [$busy] = newDevice($this, $venue, $h, 'busy');
        Tenant::withoutScope(fn () => Camera::factory()->create(['edge_device_id' => $busy->id]));

        $this->deleteJson("/api/v1/edge-devices/{$busy->id}", [], $h)->assertStatus(409)->assertJsonPath('error.code', 'conflict');
        $this->deleteJson("/api/v1/edge-devices/{$free->id}", [], $h)->assertNoContent();
        expect(Tenant::withoutScope(fn () => EdgeDevice::find($free->id)))->toBeNull();
    });

    it('is limited to owner, manager and installer of the venue', function (Role $role, bool $allowed) {
        [$org, $venue] = edgeCtx();
        [, , $h] = edgeCtx($role, $org, $venue);

        $res = $this->postJson("/api/v1/venues/{$venue->id}/edge-devices", ['name' => 'x'], $h);
        $allowed ? $res->assertCreated() : $res->assertForbidden();
        $list = $this->getJson("/api/v1/venues/{$venue->id}/edge-devices", $h);
        $allowed ? $list->assertOk() : $list->assertForbidden();
    })->with([
        'owner' => [Role::Owner, true], 'manager' => [Role::Manager, true], 'installer' => [Role::Installer, true],
        'host' => [Role::Host, false], 'waiter' => [Role::Waiter, false],
    ]);
});

describe('activation', function () {
    it('exchanges the code for a token exactly once', function () {
        [$org, $venue, $h] = edgeCtx();
        [$device, $code] = newDevice($this, $venue, $h);

        $res = activate($this, strtolower(substr($code, 0, 4).' - '.substr($code, 4))) // user-friendly input is normalized
            ->assertOk()
            ->assertJsonPath('data.device_id', $device->id)
            ->assertJsonPath('data.poll_interval_sec', 5)
            ->assertJsonPath('data.heartbeat_interval_sec', 30)
            ->assertHeader('X-Server-Time');
        $token = $res->json('data.device_token');

        expect($token)->toMatch('/^hv_'.$device->id.'_[A-Za-z0-9]{40}$/');
        $device->refresh();
        expect($device->token_hash)->toBe(hash('sha256', $token))
            ->and($device->activation_code_hash)->toBeNull()
            ->and($device->activation_expires_at)->toBeNull()
            ->and($device->agent_version)->toBe('1.0.0')
            ->and($device->metrics['hostname'])->toBe('hv-edge-01')
            ->and($device->status)->toBe(EdgeDeviceStatus::Pending);
        expect(AuditLog::withoutGlobalScopes()->where('action', 'edge_device.activated')->where('organization_id', $org->id)->exists())->toBeTrue();

        // Second use of the same code fails; the first token keeps working.
        activate($this, $code)->assertStatus(422)->assertJsonPath('error.code', 'invalid_activation_code');
        $this->getJson('/api/edge/v1/_probe/whoami', edgeBearer($token))->assertOk()->assertJsonPath('data.device_id', $device->id);
        expect($device->fresh()->token_hash)->toBe(hash('sha256', $token));
    });

    it('rejects an expired code', function () {
        [, $venue, $h] = edgeCtx();
        [$device, $code] = newDevice($this, $venue, $h);
        $device->forceFill(['activation_expires_at' => now()->subMinute()])->save();

        activate($this, $code)->assertStatus(422)->assertJsonPath('error.code', 'invalid_activation_code');
        expect($device->fresh()->token_hash)->toBeNull();
    });

    it('rejects unknown, malformed and ambiguous codes', function (string $code) {
        activate($this, $code)->assertStatus(422)->assertJsonPath('error.code', 'invalid_activation_code')->assertHeader('X-Server-Time');
    })->with(['ZZZZZZZZ', 'SHORT', 'AAAA0000', 'AAAAIIII', '!!!!!!!!']);

    it('requires the activation_code field', function () {
        $this->postJson('/api/edge/v1/activate', [])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    });

    it('issues a new code only for the device, replacing the old one', function () {
        [, $venue, $h] = edgeCtx();
        [$device, $old] = newDevice($this, $venue, $h);
        $new = app(DeviceActivation::class)->issueCode($device);

        activate($this, $old)->assertStatus(422);
        activate($this, $new)->assertOk();
    });

    it('does not activate a disabled device or a device of a suspended organization', function () {
        [, $venue, $h] = edgeCtx();
        [$device, $code] = newDevice($this, $venue, $h);
        $device->forceFill(['status' => EdgeDeviceStatus::Disabled])->save();
        activate($this, $code)->assertStatus(422);

        [$org2, $venue2, $h2] = edgeCtx();
        [, $code2] = newDevice($this, $venue2, $h2);
        $org2->update(['status' => 'suspended']);
        activate($this, $code2)->assertStatus(403)->assertJsonPath('error.code', 'device_not_activated')->assertJsonPath('error.details.reason', 'subscription');
    });

    it('rate-limits activation attempts per IP', function () {
        foreach (range(1, 10) as $i) {
            activate($this, 'ZZZZZZZZ')->assertStatus(422);
        }

        activate($this, 'ZZZZZZZZ')->assertStatus(429)->assertJsonPath('error.code', 'rate_limited');
    });
});

describe('edge guard', function () {
    function activeDevice($test): array
    {
        [$org, $venue, $h] = edgeCtx();
        [$device, $code] = newDevice($test, $venue, $h);
        $token = activate($test, $code)->json('data.device_token');

        return [$org, $device, $token, $h];
    }

    it('authenticates by token, scopes the tenant and sends X-Server-Time', function () {
        [$org, $device, $token] = activeDevice($this);

        $res = $this->getJson('/api/edge/v1/_probe/whoami', edgeBearer($token))
            ->assertOk()
            ->assertJsonPath('data.organization_id', $org->id)
            ->assertHeader('X-Server-Time');

        expect(Carbon\Carbon::parse($res->headers->get('X-Server-Time'))->diffInSeconds(now(), true))->toBeLessThan(5)
            ->and($res->headers->get('X-Server-Time'))->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/');
    });

    it('answers 401 with the time header for missing, wrong or foreign-format tokens', function (?string $token) {
        $headers = $token === null ? [] : edgeBearer($token);

        $this->getJson('/api/edge/v1/_probe/whoami', $headers)
            ->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated')->assertHeader('X-Server-Time');
    })->with([null, 'hv_1_'.'a', 'garbage', 'hv_999_'.'abcdefghijklmnopqrstuvwxyzabcdefghijklmn']);

    it('does not accept a user (Sanctum) token as a device token', function () {
        [, , $h] = edgeCtx();

        $this->getJson('/api/edge/v1/_probe/whoami', ['Authorization' => $h['Authorization']])->assertUnauthorized();
    });

    it('does not accept a token whose id was altered', function () {
        [, $device, $token] = activeDevice($this);
        $forged = preg_replace('/^hv_\d+_/', 'hv_'.($device->id + 1).'_', $token);

        $this->getJson('/api/edge/v1/_probe/whoami', edgeBearer($forged))->assertUnauthorized();
    });

    it('answers 403 device_not_activated for a disabled device and recovers when re-enabled', function () {
        [, $device, $token, $h] = activeDevice($this);

        $this->patchJson("/api/v1/edge-devices/{$device->id}", ['status' => 'disabled'], $h)->assertOk();
        $this->getJson('/api/edge/v1/_probe/whoami', edgeBearer($token))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'device_not_activated')
            ->assertJsonPath('error.details.reason', 'disabled')
            ->assertHeader('X-Server-Time');

        $this->patchJson("/api/v1/edge-devices/{$device->id}", ['status' => 'enabled'], $h)->assertOk();
        $this->getJson('/api/edge/v1/_probe/whoami', edgeBearer($token))->assertOk();
    });

    it('answers 403 reason=subscription when the organization is suspended or the trial is over', function () {
        $this->seed(PlanSeeder::class);
        [$org, , $token] = activeDevice($this);

        $org->update(['status' => 'suspended']);
        $this->getJson('/api/edge/v1/_probe/whoami', edgeBearer($token))
            ->assertForbidden()->assertJsonPath('error.code', 'device_not_activated')->assertJsonPath('error.details.reason', 'subscription');

        $org->update(['status' => 'trial', 'trial_ends_at' => now()->subMinute(), 'plan_id' => Plan::where('code', 'starter')->value('id')]);
        $this->getJson('/api/edge/v1/_probe/whoami', edgeBearer($token))->assertForbidden()->assertJsonPath('error.details.reason', 'subscription');

        $org->update(['status' => 'trial', 'trial_ends_at' => now()->addDay()]);
        $this->getJson('/api/edge/v1/_probe/whoami', edgeBearer($token))->assertOk();
    });

    it('rate-limits a device at 600 requests per minute, independently per device', function () {
        [, , $token] = activeDevice($this);
        [, , $other] = activeDevice($this);

        foreach (range(1, 600) as $i) {
            $this->getJson('/api/edge/v1/_probe/whoami', edgeBearer($token))->assertOk();
        }
        $this->getJson('/api/edge/v1/_probe/whoami', edgeBearer($token))->assertStatus(429)->assertJsonPath('error.code', 'rate_limited')->assertHeader('X-Server-Time');
        $this->getJson('/api/edge/v1/_probe/whoami', edgeBearer($other))->assertOk();
    });
});

describe('route protection', function () {
    it('puts every API route behind auth:sanctum or auth:edge except the public whitelist', function () {
        $whitelist = [
            'api/v1/health',
            'api/v1/auth/login', 'api/v1/auth/register', 'api/v1/auth/two-factor/verify',
            'api/v1/auth/password/forgot', 'api/v1/auth/password/reset',
            'api/v1/invitations/{token}', 'api/v1/invitations/{token}/accept',
            'api/edge/v1/activate',
        ];

        $open = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => str_starts_with($r->uri(), 'api/') && ! str_contains($r->uri(), '_probe') && ! str_starts_with($r->uri(), 'api/documentation') && ! str_starts_with($r->uri(), 'api/docs'))
            ->reject(fn ($r) => in_array('auth:sanctum', $r->gatherMiddleware(), true) || in_array('auth:edge', $r->gatherMiddleware(), true)
                || in_array('edge', $r->gatherMiddleware(), true))
            ->map(fn ($r) => $r->uri())
            ->reject(fn ($uri) => in_array($uri, $whitelist, true))
            ->values()->all();

        expect($open)->toBe([]);

        // Edge routes never accept user tokens: they must use the edge group.
        $edgeWithoutGuard = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => str_starts_with($r->uri(), 'api/edge/v1/') && $r->uri() !== 'api/edge/v1/activate' && ! str_contains($r->uri(), '_probe'))
            ->reject(fn ($r) => in_array('edge', $r->gatherMiddleware(), true))
            ->map(fn ($r) => $r->uri())->values()->all();
        expect($edgeWithoutGuard)->toBe([]);
    });
});
