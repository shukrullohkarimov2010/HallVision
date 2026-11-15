<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Camera;
use App\Models\EdgeCommand;
use App\Models\EdgeDevice;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\User;
use App\Models\Venue;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Database\Seeders\PlanSeeder;

function adminHeaders(): array
{
    $admin = User::factory()->superAdmin()->create(['name' => 'Root']);

    return ['Authorization' => 'Bearer '.$admin->createToken('t')->plainTextToken];
}

function adminOrg(string $status = 'active', string $name = 'Org'): array
{
    $org = Organization::factory()->create(['status' => $status, 'name' => $name]);
    $owner = User::factory()->create();
    Membership::factory()->create(['user_id' => $owner->id, 'organization_id' => $org->id, 'role' => Role::Owner]);
    $venue = Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $org->id]));

    return [$org, $owner, $venue];
}

it('lists organizations across tenants with filters', function () {
    [$a] = adminOrg('active', 'Alpha Cafe');
    [$b] = adminOrg('suspended', 'Beta Bar');
    $h = adminHeaders();

    $this->getJson('/api/v1/admin/organizations', $h)->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.venues_count', 1)->assertJsonPath('data.0.members_count', 1);
    $this->getJson('/api/v1/admin/organizations?status=suspended', $h)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $b->id);
    $this->getJson('/api/v1/admin/organizations?q=alpha', $h)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $a->id);
    $this->getJson('/api/v1/admin/organizations?status=sleeping', $h)->assertStatus(422);
});

it('changes status, plan and trial of an organization with audit', function () {
    $this->seed(PlanSeeder::class);
    [$org] = adminOrg('trial');
    $pro = Plan::where('code', 'pro')->value('id');

    $this->patchJson("/api/v1/admin/organizations/{$org->id}", ['status' => 'active', 'plan_id' => $pro, 'trial_ends_at' => '2026-12-31T00:00:00Z'], adminHeaders())
        ->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.plan.code', 'pro')->assertJsonPath('data.trial_ends_at', '2026-12-31T00:00:00Z');

    $log = AuditLog::withoutGlobalScopes()->where('action', 'admin.organization_updated')->firstOrFail();
    expect($log->organization_id)->toBe($org->id)->and($log->before['status'])->toBe('trial')->and($log->after['status'])->toBe('active');
    $this->patchJson("/api/v1/admin/organizations/{$org->id}", ['plan_id' => 999999], adminHeaders())->assertStatus(422);
    $this->patchJson('/api/v1/admin/organizations/999999', ['status' => 'active'], adminHeaders())->assertNotFound();
});

it('shows devices of every organization, their metrics, and queues commands', function () {
    [$org, , $venue] = adminOrg();
    [$org2, , $venue2] = adminOrg();
    $online = Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id, 'status' => 'online', 'metrics' => ['cpu_pct' => 40]]));
    Tenant::withoutScope(fn () => EdgeDevice::factory()->create(['venue_id' => $venue2->id, 'organization_id' => $org2->id, 'status' => 'offline']));
    Tenant::withoutScope(fn () => Camera::factory()->create(['edge_device_id' => $online->id, 'name' => 'Hall-1']));
    $h = adminHeaders();

    $this->getJson('/api/v1/admin/edge-devices', $h)->assertOk()->assertJsonPath('meta.total', 2);
    $this->getJson('/api/v1/admin/edge-devices?status=online', $h)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.organization_id', $org->id)->assertJsonPath('data.0.cameras_count', 1);
    $this->getJson("/api/v1/admin/edge-devices/{$online->id}/metrics", $h)->assertOk()->assertJsonPath('data.metrics.cpu_pct', 40)->assertJsonPath('data.cameras.0.name', 'Hall-1');

    $this->postJson("/api/v1/admin/edge-devices/{$online->id}/commands", ['type' => 'refresh_config'], $h)->assertStatus(202)->assertJsonPath('data.type', 'refresh_config');
    $this->postJson("/api/v1/admin/edge-devices/{$online->id}/commands", ['type' => 'self_destruct'], $h)->assertStatus(422);
    expect(EdgeCommand::withoutGlobalScopes()->where('edge_device_id', $online->id)->value('type')->value)->toBe('refresh_config')
        ->and(AuditLog::withoutGlobalScopes()->where('action', 'admin.device_command')->count())->toBe(1);
});

it('reports platform statistics', function () {
    adminOrg('active');
    adminOrg('trial');

    $data = $this->getJson('/api/v1/admin/stats', adminHeaders())->assertOk()->json('data');

    expect($data['organizations'])->toMatchArray(['total' => 2, 'active' => 1, 'trial' => 1, 'suspended' => 0])
        ->and($data['venues'])->toBe(2)->and($data)->toHaveKeys(['devices', 'cameras', 'events_last_24h', 'queues', 'server_time']);
});

it('impersonates a user for 30 minutes with audit, never a super admin', function () {
    [$org, $owner] = adminOrg();
    $h = adminHeaders();

    $res = $this->postJson("/api/v1/admin/impersonate/{$owner->id}", [], $h)->assertCreated()->assertJsonPath('data.user.id', $owner->id)->assertJsonPath('data.impersonated_by.name', 'Root');
    $token = $res->json('data.token');
    expect(CarbonImmutable::parse($res->json('data.expires_at'))->diffInMinutes(now(), true))->toBeGreaterThan(29)->toBeLessThan(31);
    $this->getJson('/api/v1/auth/me', ['Authorization' => 'Bearer '.$token])->assertOk()->assertJsonPath('data.user.id', $owner->id);
    expect(AuditLog::withoutGlobalScopes()->where('action', 'admin.impersonate')->where('organization_id', $org->id)->exists())->toBeTrue();

    $this->travel(31)->minutes();
    $this->getJson('/api/v1/auth/me', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
    $this->travelBack();

    $other = User::factory()->superAdmin()->create();
    $this->postJson("/api/v1/admin/impersonate/{$other->id}", [], $h)->assertForbidden();
    $this->postJson('/api/v1/admin/impersonate/999999', [], $h)->assertNotFound();
});

it('is closed to everyone but super admins', function (Role $role) {
    [$org, , $venue] = adminOrg();
    $user = User::factory()->create();
    Membership::factory()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'role' => $role, 'venue_id' => $role === Role::Owner ? null : $venue->id]);
    $h = ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken];

    foreach (['get' => '/api/v1/admin/organizations', 'getStats' => '/api/v1/admin/stats', 'getDevices' => '/api/v1/admin/edge-devices'] as $url) {
        $this->getJson($url, $h)->assertForbidden();
    }
    $this->postJson("/api/v1/admin/impersonate/{$user->id}", [], $h)->assertForbidden();
    $this->getJson('/api/v1/admin/stats')->assertUnauthorized();
})->with([Role::Owner, Role::Manager, Role::Waiter]);
