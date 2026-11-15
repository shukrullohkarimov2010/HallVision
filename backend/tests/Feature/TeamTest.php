<?php

use App\Enums\Role;
use App\Mail\InvitationMail;
use App\Models\AuditLog;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Models\Venue;
use App\Services\Team\InvitationService;
use App\Support\Tenant;
use Illuminate\Support\Facades\Mail;

function teamCtx(Role $role = Role::Owner, ?Venue $venue = null, ?Organization $org = null): array
{
    $org ??= Organization::factory()->create();
    $user = User::factory()->create();
    Membership::factory()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'role' => $role, 'venue_id' => $role === Role::Owner ? null : $venue?->id]);
    app('auth')->forgetGuards();

    return [$org, $user, ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Organization-Id' => (string) $org->id]];
}

function teamVenue(Organization $org): Venue
{
    return Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $org->id]));
}

/** Invites by e-mail and returns the plain token taken from the sent mail. */
function inviteToken($test, array $headers, array $body): string
{
    Mail::fake();
    $test->postJson('/api/v1/invitations', $body, $headers)->assertCreated();
    $token = null;
    Mail::assertSent(InvitationMail::class, function (InvitationMail $m) use (&$token) {
        parse_str((string) parse_url($m->acceptUrl, PHP_URL_QUERY), $q);
        $token = $q['token'];

        return true;
    });

    return $token;
}

describe('invitation cycle', function () {
    it('sends a mail with the accept link, shows the invitation publicly and accepts it', function () {
        Mail::fake();
        [$org, $owner, $h] = teamCtx();
        $venue = teamVenue($org);

        $res = $this->postJson('/api/v1/invitations', ['email' => 'New@Cafe.kz', 'role' => 'waiter', 'venue_id' => $venue->id], $h)
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.email', 'new@cafe.kz')
            ->assertJsonMissingPath('data.accept_url')
            ->assertJsonMissingPath('data.token_hash');

        $token = null;
        Mail::assertSent(InvitationMail::class, function (InvitationMail $m) use (&$token, $org) {
            $token = $m->acceptUrl;

            return $m->hasTo('new@cafe.kz')
                && str_starts_with($m->acceptUrl, config('app.frontend_url').'/accept-invite?token=')
                && str_contains($m->render(), $m->acceptUrl)
                && $m->invitation->organization->is($org);
        });
        parse_str((string) parse_url($token, PHP_URL_QUERY), $q);
        $token = $q['token'];

        // Only the hash is stored.
        $stored = Invitation::withoutGlobalScopes()->find($res->json('data.id'));
        expect($stored->token_hash)->toBe(hash('sha256', $token))->and($stored->expires_at->isFuture())->toBeTrue();

        app('auth')->forgetGuards();
        $this->getJson("/api/v1/invitations/{$token}")
            ->assertOk()
            ->assertJsonPath('data.organization.id', $org->id)
            ->assertJsonPath('data.venue.id', $venue->id)
            ->assertJsonPath('data.role', 'waiter');

        $this->postJson("/api/v1/invitations/{$token}/accept", ['name' => 'Aidar', 'password' => 'Password12345'])
            ->assertOk()
            ->assertJsonPath('data.user.email', 'new@cafe.kz')
            ->assertJsonPath('data.user.memberships.0.role', 'waiter')
            ->assertJsonPath('data.user.memberships.0.venue_id', $venue->id)
            ->assertJsonStructure(['data' => ['token', 'organizations']]);

        expect(Membership::withoutGlobalScopes()->where('organization_id', $org->id)->where('role', 'waiter')->count())->toBe(1)
            ->and(AuditLog::withoutGlobalScopes()->where('action', 'invitation.created')->where('organization_id', $org->id)->exists())->toBeTrue()
            ->and(AuditLog::withoutGlobalScopes()->where('action', 'invitation.accepted')->where('organization_id', $org->id)->exists())->toBeTrue();

        // Single use.
        $this->postJson("/api/v1/invitations/{$token}/accept", ['name' => 'Aidar', 'password' => 'Password12345'])
            ->assertStatus(409)->assertJsonPath('error.code', 'conflict');
        $this->getJson("/api/v1/invitations/{$token}")->assertOk()->assertJsonPath('data.status', 'accepted');
    });

    it('rejects an expired invitation and an unknown token', function () {
        [, , $h] = teamCtx();
        $token = inviteToken($this, $h, ['email' => 'x@cafe.kz', 'role' => 'host']);
        Invitation::withoutGlobalScopes()->update(['expires_at' => now()->subMinute()]);

        $this->getJson("/api/v1/invitations/{$token}")->assertOk()->assertJsonPath('data.status', 'expired');
        $this->postJson("/api/v1/invitations/{$token}/accept", ['name' => 'Xx', 'password' => 'Password12345'])->assertStatus(409);
        $this->getJson('/api/v1/invitations/nope')->assertNotFound()->assertJsonPath('error.code', 'not_found');
        $this->postJson('/api/v1/invitations/nope/accept', ['name' => 'Xx', 'password' => 'Password12345'])->assertNotFound();
    });

    it('requires a strong password for a new account', function () {
        [, , $h] = teamCtx();
        $token = inviteToken($this, $h, ['email' => 'x@cafe.kz', 'role' => 'host']);

        $this->postJson("/api/v1/invitations/{$token}/accept", ['name' => 'Xx', 'password' => 'short'])
            ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        expect(User::where('email', 'x@cafe.kz')->exists())->toBeFalse();
    });

    it('lets an existing user join another organization only with their password', function () {
        [$org, , $h] = teamCtx();
        $existing = User::factory()->create(['email' => 'old@cafe.kz', 'password' => 'Password12345']);
        $token = inviteToken($this, $h, ['email' => 'old@cafe.kz', 'role' => 'manager']);

        $this->postJson("/api/v1/invitations/{$token}/accept", ['name' => 'Whatever', 'password' => 'WrongPassword1'])
            ->assertStatus(422);
        $this->postJson("/api/v1/invitations/{$token}/accept", ['name' => 'Whatever', 'password' => 'Password12345'])
            ->assertOk()->assertJsonPath('data.user.id', $existing->id);

        expect($existing->fresh()->name)->not->toBe('Whatever')
            ->and(Membership::withoutGlobalScopes()->where('user_id', $existing->id)->where('organization_id', $org->id)->where('role', 'manager')->exists())->toBeTrue();
    });

    it('returns the link for phone invitations instead of mailing', function () {
        Mail::fake();
        [, , $h] = teamCtx();

        $res = $this->postJson('/api/v1/invitations', ['phone' => '+77011234567', 'role' => 'waiter'], $h)->assertCreated();

        Mail::assertNothingSent();
        expect($res->json('data.accept_url'))->toStartWith(config('app.frontend_url').'/accept-invite?token=');
    });

    it('supersedes a pending invitation for the same contact and refuses current members', function () {
        [, , $h] = teamCtx();
        $first = inviteToken($this, $h, ['email' => 'x@cafe.kz', 'role' => 'host']);
        $second = inviteToken($this, $h, ['email' => 'x@cafe.kz', 'role' => 'host']);

        expect($first)->not->toBe($second);
        $this->getJson("/api/v1/invitations/{$first}")->assertNotFound();
        $this->getJson("/api/v1/invitations/{$second}")->assertOk();

        $this->postJson("/api/v1/invitations/{$second}/accept", ['name' => 'Xx', 'password' => 'Password12345'])->assertOk();
        app('auth')->forgetGuards();
        $this->postJson('/api/v1/invitations', ['email' => 'x@cafe.kz', 'role' => 'host'], $h)->assertStatus(422);
    });

    it('validates the payload', function (array $payload, string $field) {
        [, , $h] = teamCtx();

        $this->postJson('/api/v1/invitations', $payload, $h)
            ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')->assertJsonValidationErrorFor($field, 'error.details');
    })->with([
        'no contact' => [['role' => 'host'], 'email'],
        'both contacts' => [['role' => 'host', 'email' => 'a@b.kz', 'phone' => '+77011234567'], 'email'],
        'bad email' => [['role' => 'host', 'email' => 'nope'], 'email'],
        'bad phone' => [['role' => 'host', 'phone' => '8701'], 'phone'],
        'bad role' => [['role' => 'god', 'email' => 'a@b.kz'], 'role'],
        'missing role' => [['email' => 'a@b.kz'], 'role'],
        'unknown venue' => [['role' => 'host', 'email' => 'a@b.kz', 'venue_id' => 999999], 'venue_id'],
    ]);

    it('does not accept a venue of another organization', function () {
        [, , $h] = teamCtx();
        $foreign = teamVenue(Organization::factory()->create());

        $this->postJson('/api/v1/invitations', ['email' => 'a@b.kz', 'role' => 'host', 'venue_id' => $foreign->id], $h)
            ->assertStatus(422)->assertJsonValidationErrorFor('venue_id', 'error.details');
    });

    it('does not allow a venue-scoped owner role', function () {
        [$org, , $h] = teamCtx();
        $venue = teamVenue($org);

        $this->postJson('/api/v1/invitations', ['email' => 'a@b.kz', 'role' => 'owner', 'venue_id' => $venue->id], $h)->assertStatus(422);
    });
});

describe('invitation permissions', function () {
    it('denies roles without team rights', function (Role $role) {
        [$org] = teamCtx();
        $venue = teamVenue($org);
        [, , $h] = teamCtx($role, $venue, $org);

        $this->postJson('/api/v1/invitations', ['email' => 'a@b.kz', 'role' => 'waiter'], $h)->assertForbidden();
        $this->getJson('/api/v1/team', $h)->assertForbidden();
    })->with([Role::Host, Role::Waiter, Role::Installer]);

    it('limits a manager to roles up to manager', function () {
        Mail::fake();
        [$org] = teamCtx();
        [, , $h] = teamCtx(Role::Manager, null, $org); // organization-wide manager

        $this->postJson('/api/v1/invitations', ['email' => 'a@b.kz', 'role' => 'owner'], $h)->assertForbidden();
        $this->postJson('/api/v1/invitations', ['email' => 'a@b.kz', 'role' => 'manager'], $h)->assertCreated();
        $this->postJson('/api/v1/invitations', ['email' => 'b@b.kz', 'role' => 'waiter'], $h)->assertCreated();
    });

    it('limits a venue manager to their own venue', function () {
        Mail::fake();
        [$org] = teamCtx();
        $mine = teamVenue($org);
        $other = teamVenue($org);
        [, , $h] = teamCtx(Role::Manager, $mine, $org);

        $this->postJson('/api/v1/invitations', ['email' => 'a@b.kz', 'role' => 'waiter', 'venue_id' => $mine->id], $h)->assertCreated();
        $this->postJson('/api/v1/invitations', ['email' => 'b@b.kz', 'role' => 'waiter', 'venue_id' => $other->id], $h)->assertForbidden();
        $this->postJson('/api/v1/invitations', ['email' => 'c@b.kz', 'role' => 'waiter'], $h)->assertForbidden(); // org-wide
    });

    it('lets an owner invite another owner (organization-wide)', function () {
        Mail::fake();
        [, , $h] = teamCtx();

        $this->postJson('/api/v1/invitations', ['email' => 'co@b.kz', 'role' => 'owner'], $h)->assertCreated();
    });

    it('requires authentication to create an invitation', function () {
        $this->postJson('/api/v1/invitations', ['email' => 'a@b.kz', 'role' => 'waiter'])->assertUnauthorized();
    });
});

describe('team', function () {
    it('lists members of the organization with a venue filter', function () {
        [$org, $owner, $h] = teamCtx();
        $v1 = teamVenue($org);
        $v2 = teamVenue($org);
        $w1 = User::factory()->create();
        $w2 = User::factory()->create();
        Membership::factory()->create(['user_id' => $w1->id, 'organization_id' => $org->id, 'role' => Role::Waiter, 'venue_id' => $v1->id]);
        Membership::factory()->create(['user_id' => $w2->id, 'organization_id' => $org->id, 'role' => Role::Waiter, 'venue_id' => $v2->id]);
        teamCtx(); // a foreign organization must never leak

        $this->getJson('/api/v1/team', $h)->assertOk()->assertJsonPath('meta.total', 3);

        $ids = collect($this->getJson("/api/v1/team?venue_id={$v1->id}", $h)->assertOk()->json('data'))->pluck('user.id')->all();
        expect($ids)->toContain($owner->id, $w1->id)->not->toContain($w2->id);

        $this->getJson('/api/v1/team?venue_id=999999', $h)->assertNotFound();
    });

    it('shows a venue manager only people of their venue', function () {
        [$org, $owner] = teamCtx();
        $mine = teamVenue($org);
        $other = teamVenue($org);
        [, $manager, $h] = teamCtx(Role::Manager, $mine, $org);
        $w = User::factory()->create();
        $wOther = User::factory()->create();
        Membership::factory()->create(['user_id' => $w->id, 'organization_id' => $org->id, 'role' => Role::Waiter, 'venue_id' => $mine->id]);
        Membership::factory()->create(['user_id' => $wOther->id, 'organization_id' => $org->id, 'role' => Role::Waiter, 'venue_id' => $other->id]);

        $ids = collect($this->getJson('/api/v1/team', $h)->assertOk()->json('data'))->pluck('user.id')->all();

        expect($ids)->toContain($w->id, $manager->id)->not->toContain($wOther->id)->not->toContain($owner->id);
        $this->getJson("/api/v1/team?venue_id={$other->id}", $h)->assertForbidden();
    });

    it('changes a role and audits before/after', function () {
        [$org, , $h] = teamCtx();
        $w = User::factory()->create();
        $m = Membership::factory()->create(['user_id' => $w->id, 'organization_id' => $org->id, 'role' => Role::Waiter]);

        $this->patchJson("/api/v1/team/{$m->id}", ['role' => 'host'], $h)
            ->assertOk()->assertJsonPath('data.role', 'host')->assertJsonPath('data.user.id', $w->id);

        $log = AuditLog::withoutGlobalScopes()->where('action', 'team.role_changed')->where('organization_id', $org->id)->first();
        expect(Membership::withoutGlobalScopes()->find($m->id)->role)->toBe(Role::Host)
            ->and($log->before)->toBe(['role' => 'waiter'])
            ->and($log->after)->toBe(['role' => 'host']);
    });

    it('does not let a manager touch or create owners', function () {
        [$org, $owner] = teamCtx();
        $ownerMembership = Membership::withoutGlobalScopes()->where('user_id', $owner->id)->first();
        [, , $h] = teamCtx(Role::Manager, null, $org);
        $w = User::factory()->create();
        $wm = Membership::factory()->create(['user_id' => $w->id, 'organization_id' => $org->id, 'role' => Role::Waiter]);

        $this->patchJson("/api/v1/team/{$ownerMembership->id}", ['role' => 'host'], $h)->assertForbidden();
        $this->deleteJson("/api/v1/team/{$ownerMembership->id}", [], $h)->assertForbidden();
        $this->patchJson("/api/v1/team/{$wm->id}", ['role' => 'owner'], $h)->assertForbidden();
        $this->patchJson("/api/v1/team/{$wm->id}", ['role' => 'host'], $h)->assertOk();
    });

    it('does not let a venue manager manage organization-wide or other-venue members', function () {
        [$org] = teamCtx();
        $mine = teamVenue($org);
        $other = teamVenue($org);
        [, , $h] = teamCtx(Role::Manager, $mine, $org);
        $orgWide = Membership::factory()->create(['organization_id' => $org->id, 'role' => Role::Host, 'venue_id' => null]);
        $foreignVenue = Membership::factory()->create(['organization_id' => $org->id, 'role' => Role::Host, 'venue_id' => $other->id]);
        $own = Membership::factory()->create(['organization_id' => $org->id, 'role' => Role::Host, 'venue_id' => $mine->id]);

        $this->deleteJson("/api/v1/team/{$orgWide->id}", [], $h)->assertForbidden();
        $this->deleteJson("/api/v1/team/{$foreignVenue->id}", [], $h)->assertForbidden();
        $this->deleteJson("/api/v1/team/{$own->id}", [], $h)->assertNoContent();
    });

    it('refuses to demote or remove the last owner but allows it when another owner exists', function () {
        [$org, $owner, $h] = teamCtx();
        $last = Membership::withoutGlobalScopes()->where('user_id', $owner->id)->first();

        $this->patchJson("/api/v1/team/{$last->id}", ['role' => 'manager'], $h)
            ->assertStatus(409)->assertJsonPath('error.code', 'conflict');
        $this->deleteJson("/api/v1/team/{$last->id}", [], $h)->assertStatus(409);
        expect(Membership::withoutGlobalScopes()->find($last->id)->role)->toBe(Role::Owner);

        $secondUser = User::factory()->create();
        $second = Membership::factory()->create(['user_id' => $secondUser->id, 'organization_id' => $org->id, 'role' => Role::Owner, 'venue_id' => null]);
        $this->patchJson("/api/v1/team/{$last->id}", ['role' => 'manager'], $h)->assertOk(); // two owners: allowed

        // The remaining owner is now the last one; the demoted manager cannot touch owners at all.
        $this->deleteJson("/api/v1/team/{$second->id}", [], $h)->assertForbidden();
        app('auth')->forgetGuards();
        $h2 = ['Authorization' => 'Bearer '.$secondUser->createToken('t')->plainTextToken, 'X-Organization-Id' => (string) $org->id];
        $this->deleteJson("/api/v1/team/{$second->id}", [], $h2)->assertStatus(409);
        $this->patchJson("/api/v1/team/{$second->id}", ['role' => 'manager'], $h2)->assertStatus(409);
        expect(Membership::withoutGlobalScopes()->find($second->id)->role)->toBe(Role::Owner);
    });

    it('counts owners per organization', function () {
        [, , $h] = teamCtx();
        [$otherOrg] = teamCtx(); // another organization has its own owner
        $m = Membership::factory()->create(['organization_id' => $otherOrg->id, 'role' => Role::Owner, 'venue_id' => null]);

        // The owner of organization A is still the last owner of A.
        $mine = Membership::withoutGlobalScopes()->where('role', 'owner')->where('organization_id', '!=', $otherOrg->id)->first();
        $this->deleteJson("/api/v1/team/{$mine->id}", [], $h)->assertStatus(409);
    });

    it('rejects a venue-scoped owner and a duplicate role', function () {
        [$org, , $h] = teamCtx();
        $venue = teamVenue($org);
        $u = User::factory()->create();
        $venueWaiter = Membership::factory()->create(['user_id' => $u->id, 'organization_id' => $org->id, 'role' => Role::Waiter, 'venue_id' => $venue->id]);
        Membership::factory()->create(['user_id' => $u->id, 'organization_id' => $org->id, 'role' => Role::Host, 'venue_id' => $venue->id]);

        $this->patchJson("/api/v1/team/{$venueWaiter->id}", ['role' => 'owner'], $h)->assertStatus(422);
        $this->patchJson("/api/v1/team/{$venueWaiter->id}", ['role' => 'host'], $h)->assertStatus(409);
        expect(Membership::withoutGlobalScopes()->find($venueWaiter->id)->role)->toBe(Role::Waiter);
    });

    it('removes a member and audits it', function () {
        [$org, , $h] = teamCtx();
        $m = Membership::factory()->create(['organization_id' => $org->id, 'role' => Role::Waiter]);

        $this->deleteJson("/api/v1/team/{$m->id}", [], $h)->assertNoContent();

        expect(Membership::withoutGlobalScopes()->find($m->id))->toBeNull()
            ->and(AuditLog::withoutGlobalScopes()->where('action', 'team.removed')->where('organization_id', $org->id)->exists())->toBeTrue();
    });
});

it('hashes tokens deterministically', function () {
    expect(InvitationService::hash('abc'))->toBe(hash('sha256', 'abc'))->and(strlen(InvitationService::hash('abc')))->toBe(64);
});
