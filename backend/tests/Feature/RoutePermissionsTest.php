<?php

use App\Enums\Role;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\User;
use App\Support\Tenant;
use Database\Seeders\PlanSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\RoutePermissions;
use Tests\Support\TenantEndpoints;

/**
 * HTTP-level role matrix (docs/08 section 4, docs/03 section 3): every tenant route answers 403 to a role the
 * matrix does not allow, and does not answer 401/403/404 to a role it allows. The guard test fails when a tenant
 * route is not registered in tests/Support/RoutePermissions.php, so a new endpoint cannot ship without a decision.
 */
const ROUTE_ROLES = ['O' => Role::Owner, 'M' => Role::Manager, 'H' => Role::Host, 'W' => Role::Waiter, 'I' => Role::Installer];

/** Allowed roles may legitimately get 404: no snapshot taken yet, notification of another recipient. */
const ROUTE_NOT_FOUND_OK = ['GET cameras/{camera}/snapshot', 'POST notifications/{notification}/ack'];

/** @return array<string, array{0: string, 1: string, 2: array<mixed>, 3: string}> */
function permissionCases(): array
{
    $cases = [];
    $all = array_merge(
        array_filter(TenantEndpoints::ENDPOINTS, fn ($e) => ! str_starts_with($e['uri'], '_probe/')),
        RoutePermissions::EXTRA,
    );
    foreach ($all as $e) {
        $key = $e['method'].' '.$e['uri'];
        $cases[$key] = [$e['method'], $e['uri'], $e['body'] ?? [], RoutePermissions::ALLOWED[$key] ?? ''];
    }

    return $cases;
}

function pathOnly(string $uri): string
{
    return explode('?', $uri)[0];
}

it('has a role rule for every tenant route', function () {
    $known = collect(array_keys(RoutePermissions::ALLOWED))
        ->map(fn ($k) => explode(' ', $k, 2)[0].' '.pathOnly(explode(' ', $k, 2)[1]))->unique()->all();

    $missing = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($r) => in_array('org', $r->gatherMiddleware(), true))
        ->filter(fn ($r) => str_starts_with($r->uri(), 'api/v1/') && ! str_starts_with($r->uri(), 'api/v1/_probe'))
        ->flatMap(function ($r) {
            $methods = array_values(array_diff($r->methods(), ['HEAD', 'OPTIONS']));
            if (in_array('PATCH', $methods, true)) {
                $methods = array_values(array_diff($methods, ['PUT']));
            }

            return collect($methods)->map(fn ($m) => $m.' '.preg_replace('#^api/v1/#', '', $r->uri()));
        })
        ->reject(fn ($sig) => in_array($sig, $known, true))
        ->values()->all();

    expect($missing)->toBe([]);
});

it('registers a rule for every isolation endpoint and no rule without an endpoint', function () {
    $cases = permissionCases();
    $noRule = array_keys(array_filter($cases, fn ($c) => $c[3] === ''));
    $orphans = array_diff(array_keys(RoutePermissions::ALLOWED), array_keys($cases));

    expect($noRule)->toBe([])->and(array_values($orphans))->toBe([]);
});

it('answers 403 to roles the matrix denies and lets the allowed ones through', function (string $method, string $uri, array $body, string $spec) {
    $this->seed(PlanSeeder::class);
    $org = Organization::factory()->create(['plan_id' => Plan::where('code', 'pro')->value('id')]); // every feature on: no 402 before the 403
    $ids = Tenant::withoutScope(fn () => TenantEndpoints::seed($org));
    $url = TenantEndpoints::uri($uri, $ids);
    $body = json_decode(strtr(json_encode($body), ['"{venue}"' => (string) $ids['venue']]), true);

    [$required, $free] = RoutePermissions::split($spec);
    $headers = [];
    foreach (ROUTE_ROLES as $letter => $role) {
        $user = User::factory()->create();
        Membership::factory()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'role' => $role, 'venue_id' => null]);
        $headers[$letter] = ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken];
    }

    foreach (ROUTE_ROLES as $letter => $role) {
        if (str_contains($required, $letter) || str_contains($free, $letter)) {
            continue;
        }
        $status = $this->json($method, $url, $body, $headers[$letter])->getStatusCode();
        expect($status)->toBe(403, "$method $uri as {$role->value}");
    }

    foreach (ROUTE_ROLES as $letter => $role) {
        if (! str_contains($required, $letter)) {
            continue;
        }
        DB::beginTransaction(); // an allowed call may delete or change the objects the next role needs
        $status = $this->json($method, $url, $body, $headers[$letter])->getStatusCode();
        DB::rollBack();
        // 404 stays possible where the object is addressed to somebody else or does not exist yet (no snapshot, other recipient).
        $denied = in_array($method.' '.$uri, ROUTE_NOT_FOUND_OK, true) ? [401, 403] : [401, 403, 404];
        expect($status)->not->toBeIn($denied, "$method $uri as {$role->value} -> $status")->and($status)->not->toBeIn([500, 502, 503, 504], "$method $uri as {$role->value}"); // 501 = heatmap, V2
    }
})->with(fn () => permissionCases());
