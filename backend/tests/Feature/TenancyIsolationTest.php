<?php

use App\Enums\Role;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Table;
use App\Models\User;
use App\Models\Venue;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\TenantEndpoints;

/**
 * Tenancy isolation (CLAUDE.md rule 5): for every tenant endpoint, a user of organization B gets 404 on
 * objects of organization A. Endpoints register themselves in tests/Support/TenantEndpoints.php.
 */
function orgWithOwner(string $name = 'Org'): array
{
    $org = Organization::factory()->create(['name' => $name]);
    $user = User::factory()->create();
    Membership::factory()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'role' => Role::Owner]);

    return [$org, $user];
}

function bearer(User $user): array
{
    // Several users call the app inside one test: drop the guards' cached user between requests.
    app('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken];
}

beforeEach(function () {
    // Probe routes exercising the same middleware chain and route-model binding as real endpoints.
    Route::middleware(['api', 'auth:sanctum', 'org'])->prefix('api/v1/_probe')->group(function () {
        Route::get('venues/{venue}', fn (Venue $venue) => ['data' => ['id' => $venue->id]]);
        Route::get('tables/{table}', fn (Table $table) => ['data' => ['id' => $table->id]]);
        Route::get('whoami', fn () => ['data' => ['organization_id' => Tenant::id()]]);
    });
});

describe('X-Organization-Id resolution', function () {
    it('uses the single organization when no header is sent', function () {
        [$org, $user] = orgWithOwner();

        $this->getJson('/api/v1/_probe/whoami', bearer($user))->assertOk()->assertJsonPath('data.organization_id', $org->id);
    });

    it('requires the header when the user belongs to several organizations', function () {
        [$a, $user] = orgWithOwner('A');
        $b = Organization::factory()->create();
        Membership::factory()->create(['user_id' => $user->id, 'organization_id' => $b->id, 'role' => Role::Manager]);

        $this->getJson('/api/v1/_probe/whoami', bearer($user))->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->getJson('/api/v1/_probe/whoami', bearer($user) + ['X-Organization-Id' => (string) $b->id])
            ->assertOk()->assertJsonPath('data.organization_id', $b->id);
    });

    it('answers 404 for an organization the user is not a member of, and for garbage ids', function () {
        [$a] = orgWithOwner('A');
        [, $userB] = orgWithOwner('B');

        $this->getJson('/api/v1/_probe/whoami', bearer($userB) + ['X-Organization-Id' => (string) $a->id])
            ->assertNotFound()->assertJsonPath('error.code', 'not_found');
        $this->getJson('/api/v1/_probe/whoami', bearer($userB) + ['X-Organization-Id' => 'abc'])->assertNotFound();
        $this->getJson('/api/v1/_probe/whoami', bearer($userB) + ['X-Organization-Id' => '999999'])->assertNotFound();
    });

    it('lets a super admin enter any organization', function () {
        [$a] = orgWithOwner('A');
        $admin = User::factory()->superAdmin()->create();

        $this->getJson('/api/v1/_probe/whoami', bearer($admin) + ['X-Organization-Id' => (string) $a->id])
            ->assertOk()->assertJsonPath('data.organization_id', $a->id);
    });

    it('rejects unauthenticated requests', function () {
        $this->getJson('/api/v1/_probe/whoami')->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');
    });
});

describe('route-model binding is tenant scoped', function () {
    it('returns 404 for venues and tables of another organization', function () {
        [$orgA, $userA] = orgWithOwner('A');
        [, $userB] = orgWithOwner('B');
        [$venueA, $tableA] = Tenant::withoutScope(function () use ($orgA) {
            $venue = Venue::factory()->create(['organization_id' => $orgA->id]);

            return [$venue, Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $orgA->id])];
        });

        $this->getJson("/api/v1/_probe/venues/{$venueA->id}", bearer($userA))->assertOk();
        $this->getJson("/api/v1/_probe/tables/{$tableA->id}", bearer($userA))->assertOk();

        $this->getJson("/api/v1/_probe/venues/{$venueA->id}", bearer($userB))->assertNotFound()->assertJsonPath('error.code', 'not_found');
        $this->getJson("/api/v1/_probe/tables/{$tableA->id}", bearer($userB))->assertNotFound();
        // even when B explicitly asks for A's organization
        $this->getJson("/api/v1/_probe/venues/{$venueA->id}", bearer($userB) + ['X-Organization-Id' => (string) $orgA->id])->assertNotFound();
    });
});

describe('every registered tenant endpoint', function () {
    it('returns 404 to a user of another organization', function (string $method, string $uri, array $body) {
        [$orgA, $userA] = orgWithOwner('A');
        [, $userB] = orgWithOwner('B');
        $ids = Tenant::withoutScope(fn () => TenantEndpoints::seed($orgA));

        $uri = TenantEndpoints::uri($uri, $ids);

        $this->json($method, $uri, $body, bearer($userB))
            ->assertNotFound();
    })->with(fn () => TenantEndpoints::all());

    it('is listed in tests/Support/TenantEndpoints.php (no endpoint can be forgotten)', function () {
        $listed = collect(TenantEndpoints::all())->map(fn ($e) => $e[0].' '.$e[1])->all();

        $missing = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => in_array('org', $r->gatherMiddleware(), true))
            ->filter(fn ($r) => str_starts_with($r->uri(), 'api/v1/') && ! str_starts_with($r->uri(), 'api/v1/_probe'))
            ->filter(fn ($r) => preg_match('/\{[a-z_]+\}/i', $r->uri()) === 1) // object-addressed endpoints
            ->filter(fn ($r) => ! in_array($r->uri(), TenantEndpoints::EXEMPT, true))
            ->flatMap(fn ($r) => collect($r->methods())->reject(fn ($m) => in_array($m, ['HEAD', 'OPTIONS', 'PUT']))->map(fn ($m) => $m.' '.$r->uri()))
            ->reject(fn ($sig) => collect($listed)->contains(fn ($l) => $l === preg_replace('/^(\S+) api\/v1\//', '$1 ', $sig) || $l === $sig))
            ->values()
            ->all();

        expect($missing)->toBe([]);
    });
});

describe('endpoints without an object id in the path', function () {
    it('does not expose organization A to a user of organization B', function () {
        [$orgA, $userA] = orgWithOwner('A');
        [$orgB, $userB] = orgWithOwner('B');
        $ids = Tenant::withoutScope(fn () => TenantEndpoints::seed($orgA));
        $venueB = Tenant::withoutScope(fn () => Venue::factory()->create(['organization_id' => $orgB->id]));

        $venues = $this->getJson('/api/v1/venues', bearer($userB))->assertOk()->json('data');
        expect(collect($venues)->pluck('id')->all())->toBe([$venueB->id]);
        $this->getJson('/api/v1/organization', bearer($userB))->assertOk()->assertJsonPath('data.id', $orgB->id);
        expect(collect($this->getJson('/api/v1/notifications', bearer($userB))->assertOk()->json('data'))->pluck('id')->all())->not->toContain($ids['notification']);
        expect(collect($this->getJson('/api/v1/team', bearer($userB))->assertOk()->json('data'))->pluck('id')->all())->not->toContain($ids['membership']);
        $this->getJson('/api/v1/audit-logs', bearer($userB))->assertOk();
    });

    it('rejects a venue_id of another organization in a request body without creating anything', function (string $uri, array $body) {
        [$orgA] = orgWithOwner('A');
        [, $userB] = orgWithOwner('B');
        $ids = Tenant::withoutScope(fn () => TenantEndpoints::seed($orgA));
        $body = json_decode(strtr(json_encode($body), ['"{venue}"' => (string) $ids['venue']]), true);

        // 404 (looked up by id) or 422 (`exists` rule scoped to the organization): never a success.
        $status = $this->postJson("/api/v1/$uri", $body, bearer($userB))->getStatusCode();
        expect($status)->toBeIn([404, 422]);
        expect(DB::table('invitations')->count())->toBe(0);
    })->with([
        'invitations' => ['invitations', ['email' => 'x@example.com', 'role' => 'waiter', 'venue_id' => '{venue}']],
        'ai-reports/generate' => ['ai-reports/generate', ['venue_id' => '{venue}', 'period_type' => 'daily', 'period_start' => '2026-11-15']],
    ]);
});

describe('super admin routes', function () {
    it('answers 403 on every /admin route to organization roles and 401 to anonymous callers', function () {
        [$orgA, $owner] = orgWithOwner('A');
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => str_starts_with($r->uri(), 'api/v1/admin/'))
            ->flatMap(fn ($r) => collect($r->methods())->reject(fn ($m) => in_array($m, ['HEAD', 'OPTIONS']))->map(fn ($m) => [$m, '/'.preg_replace('/\{\w+\}/', '1', $r->uri())]));
        expect($routes->count())->toBeGreaterThanOrEqual(7);

        foreach ($routes as [$method, $uri]) {
            $this->json($method, $uri, [], bearer($owner))->assertForbidden();
            $this->json($method, $uri)->assertUnauthorized();
        }
    });
});
