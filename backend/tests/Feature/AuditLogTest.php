<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Models\Venue;
use App\Services\Venues\VenueProvisioner;
use App\Support\Tenant;

function auditCtx(Role $role = Role::Owner, ?Organization $org = null, bool $superAdmin = false): array
{
    $org ??= Organization::factory()->create();
    $user = $superAdmin ? User::factory()->superAdmin()->create() : User::factory()->create();
    if (! $superAdmin) {
        Membership::factory()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'role' => $role, 'venue_id' => null]);
    }
    app('auth')->forgetGuards();

    return [$org, $user, ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Organization-Id' => (string) $org->id]];
}

function auditEntry(Organization $org, array $attrs = []): AuditLog
{
    return Tenant::withoutScope(fn () => AuditLog::create($attrs + [
        'organization_id' => $org->id,
        'action' => 'venue.updated',
        'subject_type' => 'Venue',
        'subject_id' => 1,
        'created_at' => now(),
    ]));
}

describe('GET /audit-logs', function () {
    it('records a threshold change with before/after and lists it', function () {
        [$org, $owner, $h] = auditCtx();
        $venue = Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $org->id]));
        Tenant::withoutScope(fn () => app(VenueProvisioner::class)->createDefaultRules($venue));

        $this->patchJson("/api/v1/venues/{$venue->id}/settings", ['thresholds' => ['wait_threshold_sec' => 420]], $h)->assertOk();

        $res = $this->getJson('/api/v1/audit-logs?action=venue.settings_updated', $h)->assertOk();
        $res->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.action', 'venue.settings_updated')
            ->assertJsonPath('data.0.subject_type', 'Venue')
            ->assertJsonPath('data.0.subject_id', $venue->id)
            ->assertJsonPath('data.0.user.id', $owner->id)
            ->assertJsonPath('data.0.before.thresholds.wait_threshold_sec', 300)
            ->assertJsonPath('data.0.after.thresholds.wait_threshold_sec', 420);
        expect($res->json('data.0.created_at'))->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/');
    });

    it('never shows entries of another organization', function () {
        [$orgA, , $hA] = auditCtx();
        [$orgB, , $hB] = auditCtx();
        auditEntry($orgA, ['action' => 'secret.a']);
        auditEntry($orgB, ['action' => 'secret.b']);

        $a = collect($this->getJson('/api/v1/audit-logs', $hA)->assertOk()->json('data'))->pluck('action')->all();
        $b = collect($this->getJson('/api/v1/audit-logs', $hB)->assertOk()->json('data'))->pluck('action')->all();

        expect($a)->toBe(['secret.a'])->and($b)->toBe(['secret.b']);
    });

    it('does not let a user read the log through another organization header', function () {
        [$orgA, , $hA] = auditCtx();
        [$orgB] = auditCtx();
        auditEntry($orgB, ['action' => 'secret.b']);

        $this->getJson('/api/v1/audit-logs', ['X-Organization-Id' => (string) $orgB->id] + $hA)->assertNotFound();
    });

    it('filters by action, user and period and sorts newest first', function () {
        [$org, $owner, $h] = auditCtx();
        $other = User::factory()->create();
        auditEntry($org, ['action' => 'zone.created', 'user_id' => $owner->id, 'created_at' => '2026-11-10 10:00:00']);
        auditEntry($org, ['action' => 'zone.deleted', 'user_id' => $other->id, 'created_at' => '2026-11-12 10:00:00']);
        auditEntry($org, ['action' => 'zone.created', 'user_id' => $other->id, 'created_at' => '2026-11-14 23:30:00']);

        $actions = fn (string $qs) => collect($this->getJson('/api/v1/audit-logs'.$qs, $h)->assertOk()->json('data'))->map(fn ($r) => $r['action'].'@'.substr($r['created_at'], 0, 10))->all();

        expect($actions(''))->toBe(['zone.created@2026-11-14', 'zone.deleted@2026-11-12', 'zone.created@2026-11-10'])
            ->and($actions('?action=zone.created'))->toBe(['zone.created@2026-11-14', 'zone.created@2026-11-10'])
            ->and($actions('?user_id='.$other->id))->toBe(['zone.created@2026-11-14', 'zone.deleted@2026-11-12'])
            ->and($actions('?from=2026-11-11'))->toBe(['zone.created@2026-11-14', 'zone.deleted@2026-11-12'])
            ->and($actions('?to=2026-11-12'))->toBe(['zone.deleted@2026-11-12', 'zone.created@2026-11-10'])
            ->and($actions('?from=2026-11-11&to=2026-11-13T00:00:00Z'))->toBe(['zone.deleted@2026-11-12'])
            ->and($actions('?action=zone.created&user_id='.$other->id.'&from=2026-11-01&to=2026-11-30'))->toBe(['zone.created@2026-11-14']);
    });

    it('paginates and validates filters', function () {
        [$org, , $h] = auditCtx();
        foreach (range(1, 5) as $i) {
            auditEntry($org);
        }

        $this->getJson('/api/v1/audit-logs?per_page=2&page=3', $h)->assertOk()
            ->assertJsonPath('meta.total', 5)->assertJsonPath('meta.last_page', 3)->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/audit-logs?from=not-a-date', $h)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->getJson('/api/v1/audit-logs?user_id=abc', $h)->assertStatus(422);
    });

    it('is available to the owner and super admin only', function (Role $role) {
        [$org] = auditCtx();
        [, , $h] = auditCtx($role, $org);

        $this->getJson('/api/v1/audit-logs', $h)->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    })->with([Role::Manager, Role::Host, Role::Waiter, Role::Installer]);

    it('allows a super admin with an organization header', function () {
        [$org] = auditCtx();
        auditEntry($org, ['action' => 'x.y']);
        [, , $h] = auditCtx(Role::Owner, $org, superAdmin: true);

        $this->getJson('/api/v1/audit-logs', $h)->assertOk()->assertJsonPath('meta.total', 1);
    });

    it('requires authentication', function () {
        $this->getJson('/api/v1/audit-logs')->assertUnauthorized();
    });
});
