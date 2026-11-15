<?php

use App\Enums\OrganizationStatus;
use App\Enums\Role;
use App\Exceptions\ApiException;
use App\Models\AuditLog;
use App\Models\Camera;
use App\Models\EdgeDevice;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Table;
use App\Models\User;
use App\Models\Venue;
use App\Services\Billing\PlanLimits;
use App\Support\Tenant;
use Database\Seeders\PlanSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

beforeEach(fn () => $this->seed(PlanSeeder::class));

function planOrg(string $planCode = 'starter', string $status = 'active', array $attrs = []): Organization
{
    return Organization::factory()->create([
        'plan_id' => Plan::where('code', $planCode)->value('id'),
        'status' => $status,
    ] + $attrs);
}

function planHeaders(Organization $org, bool $superAdmin = false): array
{
    // 2FA confirmed: some tests travel past the 2FA grace period of a new owner (T49).
    $user = ($superAdmin ? User::factory()->superAdmin() : User::factory())->create(['two_factor_confirmed_at' => now()]);
    if (! $superAdmin) {
        Membership::factory()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'role' => Role::Owner]);
    }

    return ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Organization-Id' => (string) $org->id];
}

function planVenue(Organization $org): Venue
{
    return Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $org->id]));
}

function customPlan(array $limits): Plan
{
    return Plan::factory()->create(['limits' => $limits + Plan::where('code', 'network')->first()->limits]);
}

describe('count limits', function () {
    it('blocks the second venue on starter with 402 {limit, current}', function () {
        $org = planOrg('starter');
        $h = planHeaders($org);
        planVenue($org);

        $this->postJson('/api/v1/venues', ['name' => 'Second', 'timezone' => 'Asia/Almaty'], $h)
            ->assertStatus(402)
            ->assertJsonPath('error.code', 'plan_limit_reached')
            ->assertJsonPath('error.details.limit', 1)
            ->assertJsonPath('error.details.current', 1);
        expect(Tenant::withoutScope(fn () => Venue::where('organization_id', $org->id)->count()))->toBe(1);
    });

    it('allows the first venue and unlimited plans', function () {
        $starter = planOrg('starter');
        $this->postJson('/api/v1/venues', ['name' => 'First', 'timezone' => 'Asia/Almaty'], planHeaders($starter))->assertCreated();

        $network = planOrg('network');
        $h = planHeaders($network);
        foreach (range(1, 3) as $i) {
            $this->postJson('/api/v1/venues', ['name' => "V$i", 'timezone' => 'Asia/Almaty'], $h)->assertCreated();
        }
    });

    it('blocks tables above max_tables and counts only live tables of the organization', function () {
        $org = planOrg('starter');
        $org->update(['plan_id' => customPlan(['max_tables' => 2])->id]);
        $h = planHeaders($org);
        $venue = planVenue($org);
        $other = planOrg('network');
        $otherVenue = planVenue($other);
        Tenant::withoutScope(fn () => Table::factory()->count(5)->create(['venue_id' => $otherVenue->id, 'organization_id' => $other->id]));

        $this->postJson("/api/v1/venues/{$venue->id}/tables", ['number' => 'T1'], $h)->assertCreated();
        $second = $this->postJson("/api/v1/venues/{$venue->id}/tables", ['number' => 'T2'], $h)->assertCreated();
        $this->postJson("/api/v1/venues/{$venue->id}/tables", ['number' => 'T3'], $h)
            ->assertStatus(402)->assertJsonPath('error.details.limit', 2)->assertJsonPath('error.details.current', 2);

        $this->deleteJson('/api/v1/tables/'.$second->json('data.id'), [], $h)->assertNoContent(); // soft-deleted tables free the slot
        $this->postJson("/api/v1/venues/{$venue->id}/tables", ['number' => 'T3'], $h)->assertCreated();
    });

    it('checks cameras against max_cameras', function () {
        $org = planOrg('starter');
        $org->update(['plan_id' => customPlan(['max_cameras' => 1])->id]);
        $device = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['organization_id' => $org->id, 'venue_id' => planVenue($org)->id]));

        PlanLimits::check($org->refresh(), 'max_cameras');
        Tenant::withoutScope(fn () => Camera::factory()->create(['edge_device_id' => $device->id]));

        expect(fn () => PlanLimits::check($org, 'max_cameras'))->toThrow(function (ApiException $e) {
            expect($e->status)->toBe(402)->and($e->errorCode)->toBe('plan_limit_reached')->and($e->details)->toBe(['limit' => 1, 'current' => 1]);
        });
        // Adding several at once is checked as a whole.
        expect(fn () => PlanLimits::check(planOrg('network'), 'max_cameras', 1000))->not->toThrow(ApiException::class);
    });

    it('applies pro limits during the trial', function () {
        $org = planOrg('starter', 'trial', ['trial_ends_at' => now()->addDays(10)]);
        $h = planHeaders($org);
        planVenue($org);

        $this->postJson('/api/v1/venues', ['name' => 'Second', 'timezone' => 'Asia/Almaty'], $h)->assertCreated();
        expect(PlanLimits::limit($org, 'max_venues'))->toBe(5);

        $org->update(['status' => 'active']);
        expect(PlanLimits::limit($org->refresh(), 'max_venues'))->toBe(1);
    });

    it('falls back to starter when the organization has no plan', function () {
        $org = Organization::factory()->create(['plan_id' => null, 'status' => 'active']);

        expect(PlanLimits::limit($org, 'max_venues'))->toBe(1)->and(PlanLimits::historyDays($org))->toBe(30);
    });
});

describe('plan features', function () {
    beforeEach(function () {
        Route::middleware(['api', 'auth:sanctum', 'org', 'plan.feature:ai_reports'])->get('api/v1/_probe/ai', fn () => ['data' => 'ok']);
    });

    it('closes features with 402 and details.feature', function () {
        $this->getJson('/api/v1/_probe/ai', planHeaders(planOrg('starter')))
            ->assertStatus(402)->assertJsonPath('error.code', 'plan_limit_reached')->assertJsonPath('error.details.feature', 'ai_reports');
    });

    it('opens them on pro, network and during the trial', function (string $plan, string $status) {
        $this->getJson('/api/v1/_probe/ai', planHeaders(planOrg($plan, $status, ['trial_ends_at' => now()->addDay()])))->assertOk();
    })->with([['pro', 'active'], ['network', 'active'], ['starter', 'trial']]);

    it('exposes feature flags and history depth', function () {
        $starter = planOrg('starter');
        $pro = planOrg('pro');

        expect(PlanLimits::hasFeature($starter, 'waiter_kpi'))->toBeFalse()
            ->and(PlanLimits::hasFeature($pro, 'waiter_kpi'))->toBeTrue()
            ->and(PlanLimits::hasFeature($starter, 'unknown'))->toBeFalse()
            ->and(PlanLimits::historyDays($starter))->toBe(30)
            ->and(PlanLimits::historyDays($pro))->toBe(180);
    });
});

describe('organization status gate', function () {
    it('lets trial and active organizations work', function (string $status) {
        $org = planOrg('pro', $status, ['trial_ends_at' => now()->addDays(3)]);

        $this->postJson('/api/v1/venues', ['name' => 'Venue', 'timezone' => 'Asia/Almaty'], planHeaders($org))->assertCreated();
    })->with(['trial', 'active']);

    it('keeps a suspended organization read-only for 7 days', function () {
        $org = planOrg('pro', 'suspended');
        $h = planHeaders($org);
        $venue = planVenue($org);

        $this->getJson('/api/v1/venues', $h)->assertOk();
        $this->getJson("/api/v1/venues/{$venue->id}", $h)->assertOk();
        $this->postJson('/api/v1/venues', ['name' => 'Venue', 'timezone' => 'Asia/Almaty'], $h)
            ->assertStatus(402)
            ->assertJsonPath('error.code', 'plan_limit_reached')
            ->assertJsonPath('error.details.reason', 'subscription')
            ->assertJsonPath('error.details.status', 'suspended');
        $this->patchJson("/api/v1/venues/{$venue->id}", ['name' => 'X'], $h)->assertStatus(402);

        $this->travel(7 * 24 * 60 + 1)->minutes();
        $this->getJson('/api/v1/venues', $h)->assertStatus(402)->assertJsonPath('error.details.reason', 'subscription');
        $this->getJson('/api/v1/organization', $h)->assertOk()->assertJsonPath('data.status', 'suspended');
    });

    it('blocks an expired trial that the daily job has not processed yet', function () {
        $org = planOrg('starter', 'trial', ['trial_ends_at' => now()->subHour()]);
        $h = planHeaders($org);

        $this->getJson('/api/v1/venues', $h)->assertOk();
        $this->postJson('/api/v1/venues', ['name' => 'Venue', 'timezone' => 'Asia/Almaty'], $h)->assertStatus(402);
        expect(PlanLimits::isOperational($org))->toBeFalse();
    });

    it('blocks a cancelled organization completely, except GET /organization', function () {
        $org = planOrg('pro', 'cancelled');
        $h = planHeaders($org);

        $this->getJson('/api/v1/venues', $h)->assertStatus(402);
        $this->getJson('/api/v1/organization', $h)->assertOk()->assertJsonPath('data.status', 'cancelled');
    });

    it('never blocks a super admin', function () {
        $org = planOrg('pro', 'suspended');

        $this->postJson('/api/v1/venues', ['name' => 'Venue', 'timezone' => 'Asia/Almaty'], planHeaders($org, superAdmin: true))->assertCreated();
    });

    it('tracks suspended_at with the status', function () {
        $org = planOrg('pro', 'active');
        expect($org->suspended_at)->toBeNull();

        $org->update(['status' => OrganizationStatus::Suspended]);
        $at = $org->refresh()->suspended_at;
        expect($at)->not->toBeNull();

        $org->update(['name' => 'Renamed']);
        expect($org->refresh()->suspended_at->equalTo($at))->toBeTrue();

        $org->update(['status' => OrganizationStatus::Active]);
        expect($org->refresh()->suspended_at)->toBeNull();
    });
});

describe('subscriptions:check', function () {
    function subscribe(Organization $org, string $status, $end): Subscription
    {
        return Tenant::withoutScope(fn () => Subscription::create([
            'organization_id' => $org->id,
            'plan_id' => $org->plan_id,
            'status' => $status,
            'current_period_start' => now()->subMonth(),
            'current_period_end' => $end,
        ]));
    }

    it('suspends organizations whose trial ended without a subscription and audits it', function () {
        $ended = planOrg('starter', 'trial', ['trial_ends_at' => now()->subMinute()]);
        $running = planOrg('starter', 'trial', ['trial_ends_at' => now()->addDay()]);
        $active = planOrg('pro', 'active');

        Artisan::call('subscriptions:check');

        expect($ended->refresh()->status)->toBe(OrganizationStatus::Suspended)
            ->and($ended->suspended_at)->not->toBeNull()
            ->and($running->refresh()->status)->toBe(OrganizationStatus::Trial)
            ->and($active->refresh()->status)->toBe(OrganizationStatus::Active)
            ->and(AuditLog::withoutGlobalScopes()->where('action', 'organization.suspended')->where('organization_id', $ended->id)->exists())->toBeTrue();
    });

    it('activates an expired trial that has a paid subscription', function () {
        $org = planOrg('pro', 'trial', ['trial_ends_at' => now()->subMinute()]);
        subscribe($org, 'active', now()->addMonth());

        Artisan::call('subscriptions:check');

        expect($org->refresh()->status)->toBe(OrganizationStatus::Active)->and($org->suspended_at)->toBeNull();
    });

    it('marks overdue subscriptions past_due and suspends after the grace period', function () {
        $org = planOrg('pro', 'active');
        $sub = subscribe($org, 'active', now()->subDay());
        $fresh = subscribe(planOrg('pro', 'active'), 'active', now()->addDays(10));

        Artisan::call('subscriptions:check');
        expect($sub->refresh()->status)->toBe('past_due')
            ->and($org->refresh()->status)->toBe(OrganizationStatus::Active) // still inside the grace period
            ->and($fresh->refresh()->status)->toBe('active');

        $this->travel(3)->days();
        Artisan::call('subscriptions:check');
        expect($org->refresh()->status)->toBe(OrganizationStatus::Suspended);
    });

    it('is idempotent and scheduled daily', function () {
        $org = planOrg('starter', 'trial', ['trial_ends_at' => now()->subMinute()]);

        Artisan::call('subscriptions:check');
        $at = $org->refresh()->suspended_at;
        Artisan::call('subscriptions:check');

        expect($org->refresh()->suspended_at->equalTo($at))->toBeTrue()
            ->and(AuditLog::withoutGlobalScopes()->where('action', 'organization.suspended')->count())->toBe(1);

        Artisan::call('schedule:list');
        expect(Artisan::output())->toContain('subscriptions:check');
    });
});
