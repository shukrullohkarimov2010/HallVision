<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Team\UpdateMembershipRequest;
use App\Models\Membership;
use App\Models\Venue;
use App\Services\Audit;
use App\Support\Iso;
use App\Support\PermissionMatrix;
use App\Support\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class TeamController extends Controller
{
    /** GET /team?venue_id= - members with access to the venue (own memberships + organization-wide ones). */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('team.manage');
        $user = $request->user();

        $query = Membership::query()->with('user:id,name,email,phone')->orderBy('id');

        if ($request->filled('venue_id')) {
            $venue = Venue::query()->findOrFail((int) $request->query('venue_id'));
            Gate::authorize('team.manage', $venue);
            $query->where(fn ($q) => $q->whereNull('venue_id')->orWhere('venue_id', $venue->id));
        } elseif (! $user->is_super_admin && ! $this->hasOrgWideAccess($request)) {
            // Venue-scoped managers only see people of their own venues.
            $venueIds = $user->memberships()
                ->where('organization_id', Tenant::id())
                ->whereIn('role', [Role::Owner->value, Role::Manager->value])
                ->pluck('venue_id');
            $query->whereIn('venue_id', $venueIds);
        }

        return $this->paginated($query->paginate($this->perPage($request)), fn (Membership $m) => $this->describe($m));
    }

    /** PATCH /team/{membership} - change the role. */
    public function update(UpdateMembershipRequest $request, Membership $membership): JsonResponse
    {
        $new = Role::from($request->string('role')->toString());

        // Both the current and the new role must be within the actor's rights (a manager cannot touch or create owners).
        Gate::authorize('team.manage', [$membership, $membership->role]);
        Gate::authorize('team.manage', [$membership, $new]);

        if ($new === Role::Owner && $membership->venue_id !== null) {
            throw ApiException::validation(__('validation.prohibited'), ['role' => [__('validation.prohibited')]]);
        }

        $old = $membership->role;
        DB::transaction(function () use ($membership, $old, $new): void {
            if ($old === Role::Owner && $new !== Role::Owner) {
                $this->assertNotLastOwner($membership);
            }
            try {
                $membership->forceFill(['role' => $new])->save();
            } catch (QueryException) {
                // UNIQUE(user, organization, venue, role): the person already holds that role in this scope.
                throw ApiException::conflict();
            }
        });

        if ($old !== $new) {
            Audit::log('team.role_changed', $membership, ['role' => $old->value], ['role' => $new->value]);
        }

        return response()->json(['data' => $this->describe($membership->refresh()->load('user:id,name,email,phone'))]);
    }

    /** DELETE /team/{membership} */
    public function destroy(Membership $membership): JsonResponse
    {
        Gate::authorize('team.manage', [$membership, $membership->role]);

        DB::transaction(function () use ($membership): void {
            if ($membership->role === Role::Owner) {
                $this->assertNotLastOwner($membership);
            }
            $membership->delete();
        });

        Audit::log('team.removed', $membership, ['user_id' => $membership->user_id, 'role' => $membership->role->value, 'venue_id' => $membership->venue_id], null);

        return response()->json(null, 204);
    }

    /** Locks the organization's owner rows so two concurrent demotions cannot both succeed. */
    private function assertNotLastOwner(Membership $membership): void
    {
        $owners = Membership::query()->where('role', Role::Owner->value)->lockForUpdate()->pluck('id');

        if ($owners->count() <= 1 && $owners->contains($membership->id)) {
            throw ApiException::conflict(__('errors.last_owner'));
        }
    }

    private function hasOrgWideAccess(Request $request): bool
    {
        return PermissionMatrix::hasRole($request->user(), [Role::Owner, Role::Manager], new Membership(['venue_id' => null]));
    }

    /** @return array<string, mixed> */
    private function describe(Membership $m): array
    {
        return [
            'id' => $m->id,
            'user' => ['id' => $m->user->id, 'name' => $m->user->name, 'email' => $m->user->email, 'phone' => $m->user->phone],
            'venue_id' => $m->venue_id,
            'role' => $m->role->value,
            'created_at' => Iso::format($m->created_at),
        ];
    }
}
