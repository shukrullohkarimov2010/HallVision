<?php

// T49: security checklist of docs/08 section 7 that is not covered by the feature tests of the endpoints themselves.

use App\Enums\Role;
use App\Models\EdgeDevice;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Models\Venue;
use App\Services\Edge\DeviceActivation;
use App\Support\Tenant;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;

function secMember(Role $role, int $ageDays = 0, bool $twoFactor = false): array
{
    $org = Organization::factory()->create(['status' => 'active']);
    $venue = Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $org->id]));
    $user = User::factory()->create();
    $user->forceFill([
        'created_at' => now()->subDays($ageDays),
        'two_factor_confirmed_at' => $twoFactor ? now() : null,
    ])->save();
    Membership::factory()->create([
        'user_id' => $user->id, 'organization_id' => $org->id, 'role' => $role,
        'venue_id' => $role === Role::Owner ? null : $venue->id,
    ]);
    $headers = ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Organization-Id' => (string) $org->id];

    return [$user, $org, $venue, $headers];
}

describe('mandatory 2FA for owners and super admins', function () {
    it('blocks an owner without 2FA once the grace period is over, but keeps the 2FA setup reachable', function () {
        [, , , $h] = secMember(Role::Owner, ageDays: 8);

        $this->getJson('/api/v1/organization', $h)->assertStatus(403)->assertJsonPath('error.code', 'two_factor_required');
        $this->getJson('/api/v1/venues', $h)->assertStatus(403)->assertJsonPath('error.code', 'two_factor_required');
        $this->getJson('/api/v1/auth/me', $h)->assertOk();
        $this->postJson('/api/v1/auth/two-factor/enable', [], $h)->assertOk()->assertJsonStructure(['data' => ['secret', 'otpauth_url']]);
    });

    it('lets an owner in during the grace period and after 2FA is confirmed', function () {
        [, , , $fresh] = secMember(Role::Owner, ageDays: 2);
        $this->getJson('/api/v1/organization', $fresh)->assertOk();

        [, , , $secured] = secMember(Role::Owner, ageDays: 30, twoFactor: true);
        $this->getJson('/api/v1/organization', $secured)->assertOk();
    });

    it('does not require 2FA from staff roles', function () {
        [, , $venue, $h] = secMember(Role::Waiter, ageDays: 30);
        $this->getJson("/api/v1/venues/{$venue->id}/hall-state", $h)->assertOk();
    });

    it('blocks the admin API for a super admin without 2FA', function () {
        $admin = User::factory()->create();
        $admin->forceFill(['is_super_admin' => true, 'created_at' => now()->subDays(8)])->save();
        $h = ['Authorization' => 'Bearer '.$admin->createToken('t')->plainTextToken];

        $this->getJson('/api/v1/admin/stats', $h)->assertStatus(403)->assertJsonPath('error.code', 'two_factor_required');

        $admin->forceFill(['two_factor_confirmed_at' => now()])->save();
        $this->getJson('/api/v1/admin/stats', $h)->assertOk();
    });

    it('does not let an owner switch 2FA off', function () {
        [$user, , , $h] = secMember(Role::Owner, ageDays: 30, twoFactor: true);

        $this->deleteJson('/api/v1/auth/two-factor', ['password' => 'Password123!'], $h)->assertStatus(403)
            ->assertJsonPath('error.code', 'two_factor_required');
        expect($user->fresh()->hasTwoFactorEnabled())->toBeTrue();
    });

    it('can be switched off by configuration', function () {
        config(['hallvision.enforce_two_factor' => false]);
        [, , , $h] = secMember(Role::Owner, ageDays: 30);
        $this->getJson('/api/v1/organization', $h)->assertOk();
    });
});

describe('HTTP hardening', function () {
    it('sends security headers on API responses', function () {
        [, , , $h] = secMember(Role::Owner);
        $this->getJson('/api/v1/organization', $h)->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
        $this->getJson('/api/v1/auth/me')->assertStatus(401)->assertHeader('X-Frame-Options', 'DENY');
    });

    it('answers CORS preflight only for allowed origins', function () {
        config(['cors.allowed_origins' => ['https://app.hallvision.test']]);
        $preflight = ['Access-Control-Request-Method' => 'GET', 'Access-Control-Request-Headers' => 'authorization,x-organization-id'];

        $this->options('/api/v1/auth/me', [], $preflight + ['Origin' => 'https://app.hallvision.test'])
            ->assertHeader('Access-Control-Allow-Origin', 'https://app.hallvision.test');
        $evil = $this->options('/api/v1/auth/me', [], $preflight + ['Origin' => 'https://evil.example']);
        expect($evil->headers->get('Access-Control-Allow-Origin'))->not->toBe('https://evil.example')
            ->and($evil->headers->get('Access-Control-Allow-Credentials'))->toBeNull();
    });

    it('rate limits the authenticated API at 120 requests per minute', function () {
        $user = User::factory()->create();
        $h = ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken];

        for ($i = 0; $i < 120; $i++) {
            $this->getJson('/api/v1/auth/me', $h)->assertOk();
        }
        $this->getJson('/api/v1/auth/me', $h)->assertStatus(429)->assertJsonPath('error.code', 'rate_limited')
            ->assertHeader('Retry-After');
    });
});

describe('RTSP credentials never leave the server', function () {
    it('does not echo the RTSP URL in validation errors, responses or logs', function () {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = $e->message.' '.json_encode($e->context);
        });
        [, $org, $venue, $h] = secMember(Role::Owner);
        $device = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]));
        $url = 'rtsp://admin:Sup3r-Secret@10.1.2.3:554/live';

        // 422: a valid URL next to a broken field
        $bad = $this->postJson("/api/v1/venues/{$venue->id}/cameras", ['name' => 'C', 'edge_device_id' => $device->id, 'rtsp_url' => $url, 'fps_target' => 999], $h)
            ->assertStatus(422);
        expect($bad->getContent())->not->toContain('Sup3r-Secret');

        // 422: an invalid URL is not echoed back either
        $invalid = $this->postJson("/api/v1/venues/{$venue->id}/cameras", ['name' => 'C', 'edge_device_id' => $device->id, 'rtsp_url' => 'http://admin:Sup3r-Secret@10.1.2.3/x'], $h)
            ->assertStatus(422);
        expect($invalid->getContent())->not->toContain('Sup3r-Secret');

        $created = $this->postJson("/api/v1/venues/{$venue->id}/cameras", ['name' => 'C', 'edge_device_id' => $device->id, 'rtsp_url' => $url], $h)->assertCreated();
        $id = $created->json('data.id');
        expect($created->getContent())->not->toContain('Sup3r-Secret');
        expect($this->getJson("/api/v1/venues/{$venue->id}/cameras", $h)->assertOk()->getContent())->not->toContain('Sup3r-Secret');
        expect($this->getJson('/api/v1/audit-logs', $h)->assertOk()->getContent())->not->toContain('Sup3r-Secret');
        $this->patchJson("/api/v1/cameras/{$id}", ['rtsp_url' => 'rtsp://admin:Other-Secret@10.1.2.3/live'], $h)->assertOk();

        expect(implode("\n", $logged))->not->toContain('Sup3r-Secret')->not->toContain('Other-Secret');
    });
});

describe('passwords and tokens', function () {
    it('stores passwords as bcrypt hashes and enforces the policy (>= 10 characters, letters and digits)', function () {
        $register = fn (string $password) => $this->postJson('/api/v1/auth/register', [
            'name' => 'Aidar', 'email' => 'p'.md5($password).'@example.kz', 'password' => $password,
            'organization_name' => 'Cafe', 'country' => 'KZ', 'timezone' => 'Asia/Almaty',
        ]);

        $register('abc12345')->assertStatus(422)->assertJsonValidationErrorFor('password', 'error.details');       // 8 characters
        $register('abcdefghijkl')->assertStatus(422)->assertJsonValidationErrorFor('password', 'error.details');    // no digits
        $register('1234567890123')->assertStatus(422)->assertJsonValidationErrorFor('password', 'error.details');   // no letters
        $register('abcde12345')->assertCreated();                                                                    // exactly 10

        $hash = (string) DB::table('users')->orderByDesc('id')->value('password');
        expect($hash)->toStartWith('$2y$')->and(password_verify('abcde12345', $hash))->toBeTrue()->and($hash)->not->toContain('abcde12345');
    });

    it('rate limits the public auth endpoints at 30 requests per minute per IP', function () {
        for ($i = 0; $i < 30; $i++) {
            $this->postJson('/api/v1/auth/password/forgot', ['login' => "nobody$i@example.kz"])->assertNoContent();
        }
        $this->postJson('/api/v1/auth/password/forgot', ['login' => 'nobody@example.kz'])->assertStatus(429)->assertJsonPath('error.code', 'rate_limited');
    });

    it('never writes API or device tokens to the log and stores only their hashes', function () {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = $e->message.' '.json_encode($e->context);
        });
        [$user, $org, $venue] = secMember(Role::Owner);

        $api = $user->createToken('t')->plainTextToken;
        $this->getJson('/api/v1/organization', ['Authorization' => 'Bearer '.$api, 'X-Organization-Id' => (string) $org->id])->assertOk();
        $this->getJson('/api/v1/organization', ['Authorization' => 'Bearer '.$api.'x'])->assertUnauthorized();

        $device = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]));
        $code = app(DeviceActivation::class)->issueCode($device);
        $token = $this->postJson('/api/edge/v1/activate', ['activation_code' => $code])->assertOk()->json('data.device_token');
        $this->getJson('/api/edge/v1/config', ['Authorization' => 'Bearer '.$token])->assertOk();
        $this->getJson('/api/edge/v1/config', ['Authorization' => 'Bearer '.$token.'x'])->assertUnauthorized();

        $log = implode("\n", $logged);
        expect($log)->not->toContain($token)->not->toContain(explode('|', $api, 2)[1]);
        // at rest: device token as sha256, Sanctum token as hash; the plain text is nowhere in the table
        expect(DB::table('edge_devices')->where('id', $device->id)->value('token_hash'))->toBe(hash('sha256', $token));
        expect(DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->value('token'))->not->toBe(explode('|', $api, 2)[1]);
    });
});
