<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Venues\VenueRequest;
use App\Http\Resources\VenueResource;
use App\Models\Organization;
use App\Models\Venue;
use App\Services\Audit;
use App\Services\Billing\PlanLimits;
use App\Services\Venues\VenueProvisioner;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class VenueController extends Controller
{
    public function __construct(private readonly VenueProvisioner $provisioner) {}

    public function index(Request $request): JsonResponse
    {
        $query = Venue::query()->visibleTo($request->user())->orderBy('name')->orderBy('id');

        return $this->paginated($query->paginate($this->perPage($request)), fn (Venue $v) => (new VenueResource($v))->resolve());
    }

    public function show(Venue $venue): VenueResource
    {
        Gate::authorize('hall.view', $venue);

        return new VenueResource($venue);
    }

    public function store(VenueRequest $request): JsonResponse
    {
        Gate::authorize('venue.create');
        PlanLimits::check(Organization::query()->findOrFail(Tenant::id()), 'max_venues');

        $venue = $this->provisioner->create($request->validated());
        Audit::log('venue.created', $venue, null, $venue->only(['name', 'timezone']));

        return (new VenueResource($venue->refresh()))->response()->setStatusCode(201);
    }

    public function update(VenueRequest $request, Venue $venue): VenueResource
    {
        Gate::authorize('venue.settings', $venue);
        $before = $venue->only(array_keys($request->validated()));

        $venue->fill($request->validated())->save();

        [$old, $new] = Audit::diff($before, $venue->only(array_keys($request->validated())));
        if ($new !== []) {
            Audit::log('venue.updated', $venue, $old, $new);
        }

        return new VenueResource($venue->refresh());
    }

    public function destroy(Venue $venue): JsonResponse
    {
        Gate::authorize('venue.delete', $venue);

        $venue->delete();
        Audit::log('venue.deleted', $venue, $venue->only(['name']), null);

        return response()->json(null, 204);
    }
}
