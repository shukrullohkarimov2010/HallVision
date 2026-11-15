<?php

use App\Enums\Role;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function () {
    $this->seed(PlanSeeder::class);
});

function makeUser(array $attrs = []): User
{
    return User::factory()->create(['password' => 'Password123!', ...$attrs]);
}

function register(array $override = []): TestResponse
{
    return test()->postJson('/api/v1/auth/register', [
        'name' => 'Айдар', 'email' => 'aidar@example.kz', 'password' => 'Password123!',
        'organization_name' => 'Demo Cafe', 'country' => 'KZ', 'timezone' => 'Asia/Almaty', ...$override,
    ]);
}

describe('login', function () {
    it('logs in with email and returns token, user and organizations', function () {
        $user = makeUser(['email' => 'a@x.kz']);
        $org = Organization::factory()->create();
        Membership::factory()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'role' => Role::Owner]);

        $this->postJson('/api/v1/auth/login', ['login' => 'A@x.kz', 'password' => 'Password123!', 'device_name' => 'Chrome'])
            ->assertOk()
            ->assertJsonPath('data.requires_two_factor', false)
            ->assertJsonPath('data.user.memberships.0.role', 'owner')
            ->assertJsonPath('data.user.memberships.0.venue_id', null)
            ->assertJsonPath('data.organizations.0.id', $org->id)
            ->assertJsonStructure(['data' => ['token', 'user' => ['id', 'name', 'email', 'locale', 'is_super_admin'], 'organizations']]);
    });

    it('logs in with a phone number', function () {
        makeUser(['email' => null, 'phone' => '+77001112233']);

        $this->postJson('/api/v1/auth/login', ['login' => '+7 (700) 111-22-33', 'password' => 'Password123!'])
            ->assertOk()->assertJsonPath('data.user.phone', '+77001112233');
    });

    it('rejects a wrong password with the documented error format', function () {
        makeUser(['email' => 'a@x.kz']);

        $this->postJson('/api/v1/auth/login', ['login' => 'a@x.kz', 'password' => 'nope'])
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'invalid_credentials')
            ->assertJsonStructure(['error' => ['code', 'message', 'details']]);
    });

    it('locks out after 5 failed attempts, even for the correct password', function () {
        makeUser(['email' => 'a@x.kz']);

        foreach (range(1, 5) as $i) {
            $this->postJson('/api/v1/auth/login', ['login' => 'a@x.kz', 'password' => 'bad'])->assertStatus(401);
        }

        $this->postJson('/api/v1/auth/login', ['login' => 'a@x.kz', 'password' => 'Password123!'])
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'rate_limited')
            ->assertHeader('Retry-After');
    });

    it('validates required fields', function () {
        $this->postJson('/api/v1/auth/login', [])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonValidationErrorFor('login', 'error.details');
    });

    it('localizes error messages by Accept-Language', function () {
        $this->postJson('/api/v1/auth/login', ['login' => 'a@x.kz', 'password' => 'x'], ['Accept-Language' => 'tg'])
            ->assertStatus(401)->assertJsonPath('error.message', 'Номи корбар ё рамз нодуруст аст.');
        $this->postJson('/api/v1/auth/login', ['login' => 'a@x.kz', 'password' => 'x'], ['Accept-Language' => 'en'])
            ->assertJsonPath('error.message', 'Invalid login or password.');
        // unsupported language -> default locale (ru)
        $this->postJson('/api/v1/auth/login', ['login' => 'a@x.kz', 'password' => 'x'], ['Accept-Language' => 'de-DE'])
            ->assertJsonPath('error.message', 'Неверный логин или пароль.');
    });
});

describe('register', function () {
    it('creates user, trial organization on starter plan and an owner membership', function () {
        register()->assertCreated()
            ->assertJsonPath('data.user.memberships.0.role', 'owner')
            ->assertJsonPath('data.organizations.0.plan', 'starter')
            ->assertJsonPath('data.organizations.0.status', 'trial');

        $org = Organization::first();
        expect($org->trial_ends_at->isSameDay(now()->addDays(14)))->toBeTrue()
            ->and($org->venues()->withoutGlobalScopes()->count())->toBe(0);
    });

    it('rejects weak passwords and duplicate emails', function () {
        register(['password' => 'short1'])->assertStatus(422)->assertJsonValidationErrorFor('password', 'error.details');
        register()->assertCreated();
        register(['organization_name' => 'Other'])->assertStatus(422)->assertJsonValidationErrorFor('email', 'error.details');
    });
});

describe('me and logout', function () {
    it('returns and updates the profile; changing the password requires the current one', function () {
        $user = makeUser(['email' => 'a@x.kz']);
        $token = $user->createToken('t')->plainTextToken;
        $h = ['Authorization' => "Bearer $token"];

        $this->getJson('/api/v1/auth/me', $h)->assertOk()->assertJsonPath('data.user.email', 'a@x.kz');
        $this->patchJson('/api/v1/auth/me', ['name' => 'New', 'locale' => 'tg'], $h)
            ->assertOk()->assertJsonPath('data.user.name', 'New')->assertJsonPath('data.user.locale', 'tg');
        $this->patchJson('/api/v1/auth/me', ['password' => 'NewPassword123!'], $h)->assertStatus(422);
        $this->patchJson('/api/v1/auth/me', ['password' => 'NewPassword123!', 'current_password' => 'wrong'], $h)->assertStatus(422);
        $this->patchJson('/api/v1/auth/me', ['password' => 'NewPassword123!', 'current_password' => 'Password123!'], $h)->assertOk();

        $this->postJson('/api/v1/auth/login', ['login' => 'a@x.kz', 'password' => 'NewPassword123!'])->assertOk();
    });

    it('requires authentication and revokes the token on logout', function () {
        $this->getJson('/api/v1/auth/me')->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');

        $user = makeUser();
        $token = $user->createToken('t')->plainTextToken;
        $this->postJson('/api/v1/auth/logout', [], ['Authorization' => "Bearer $token"])->assertNoContent();
        expect($user->tokens()->count())->toBe(0);
    });
});

describe('two-factor authentication', function () {
    it('runs the full flow: enable, confirm, challenge, verify, recovery code, disable', function () {
        $google = new Google2FA;
        $user = makeUser(['email' => 'a@x.kz']);
        $h = ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken];

        $enable = $this->postJson('/api/v1/auth/two-factor/enable', [], $h)->assertOk();
        $secret = $enable->json('data.secret');
        expect($enable->json('data.otpauth_url'))->toStartWith('otpauth://totp/');

        $this->postJson('/api/v1/auth/two-factor/confirm', ['code' => '000000'], $h)->assertStatus(422);
        $codes = $this->postJson('/api/v1/auth/two-factor/confirm', ['code' => $google->getCurrentOtp($secret)], $h)
            ->assertOk()->json('data.recovery_codes');
        expect($codes)->toHaveCount(8);

        $this->postJson('/api/v1/auth/two-factor/enable', [], $h)->assertStatus(409);

        // login now needs the second step
        $challenge = $this->postJson('/api/v1/auth/login', ['login' => 'a@x.kz', 'password' => 'Password123!'])
            ->assertOk()->assertJsonPath('data.requires_two_factor', true)->assertJsonMissingPath('data.token')
            ->json('data.challenge_id');

        $this->postJson('/api/v1/auth/two-factor/verify', ['challenge_id' => $challenge, 'code' => '000000'])
            ->assertStatus(401);
        $this->postJson('/api/v1/auth/two-factor/verify', ['challenge_id' => $challenge, 'code' => $google->getCurrentOtp($secret)])
            ->assertOk()->assertJsonStructure(['data' => ['token', 'user', 'organizations']]);

        // a recovery code works once
        $challenge = $this->postJson('/api/v1/auth/login', ['login' => 'a@x.kz', 'password' => 'Password123!'])->json('data.challenge_id');
        $this->postJson('/api/v1/auth/two-factor/verify', ['challenge_id' => $challenge, 'code' => $codes[0]])->assertOk();
        $challenge = $this->postJson('/api/v1/auth/login', ['login' => 'a@x.kz', 'password' => 'Password123!'])->json('data.challenge_id');
        $this->postJson('/api/v1/auth/two-factor/verify', ['challenge_id' => $challenge, 'code' => $codes[0]])->assertStatus(401);

        // disabling needs the password
        $this->deleteJson('/api/v1/auth/two-factor', ['password' => 'wrong'], $h)->assertStatus(401);
        $this->deleteJson('/api/v1/auth/two-factor', ['password' => 'Password123!'], $h)->assertNoContent();
        $this->postJson('/api/v1/auth/login', ['login' => 'a@x.kz', 'password' => 'Password123!'])
            ->assertOk()->assertJsonPath('data.requires_two_factor', false);
    });

    it('locks the second step after repeated wrong codes', function () {
        $google = new Google2FA;
        $user = makeUser(['email' => 'a@x.kz']);
        $user->forceFill(['two_factor_secret' => $google->generateSecretKey(), 'two_factor_confirmed_at' => now()])->save();
        $challenge = $this->postJson('/api/v1/auth/login', ['login' => 'a@x.kz', 'password' => 'Password123!'])->json('data.challenge_id');

        foreach (range(1, 5) as $i) {
            $this->postJson('/api/v1/auth/two-factor/verify', ['challenge_id' => $challenge, 'code' => '111111'])->assertStatus(401);
        }
        $this->postJson('/api/v1/auth/two-factor/verify', ['challenge_id' => $challenge, 'code' => '111111'])->assertStatus(429);
    });
});

describe('password reset', function () {
    it('sends a reset link pointing to the SPA and always answers 204', function () {
        Notification::fake();
        $user = makeUser(['email' => 'a@x.kz']);

        $this->postJson('/api/v1/auth/password/forgot', ['login' => 'a@x.kz'])->assertNoContent();
        $this->postJson('/api/v1/auth/password/forgot', ['login' => 'nobody@x.kz'])->assertNoContent();

        Notification::assertSentToTimes($user, ResetPassword::class, 1);
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $n) use ($user) {
            $url = $n->toMail($user)->actionUrl;

            return str_starts_with($url, config('app.frontend_url').'/reset?') && str_contains($url, 'login=a%40x.kz');
        });
    });

    it('resets the password with a valid token and revokes tokens', function () {
        $user = makeUser(['email' => 'a@x.kz']);
        $user->createToken('old');
        $token = Password::createToken($user);

        $this->postJson('/api/v1/auth/password/reset', ['token' => 'bad', 'login' => 'a@x.kz', 'password' => 'BrandNew12345'])
            ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->postJson('/api/v1/auth/password/reset', ['token' => $token, 'login' => 'a@x.kz', 'password' => 'BrandNew12345'])
            ->assertNoContent();

        expect($user->tokens()->count())->toBe(0);
        $this->postJson('/api/v1/auth/login', ['login' => 'a@x.kz', 'password' => 'BrandNew12345'])->assertOk();
    });
});
