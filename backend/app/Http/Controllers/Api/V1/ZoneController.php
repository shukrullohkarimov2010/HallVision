<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Venues\ZoneRequest;
use App\Http\Resources\ZoneResource;
use App\Models\Venue;
use App\Models\Zone;
use App\Services\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ZoneController extends Controller
{
    public function index(Request $request, Venue $venue): JsonResponse
    {
        Gate::authorize('hall.view', $venue);

        return $this->paginated(
            $venue->zones()->orderBy('sort')->orderBy('id')->paginate($this->perPage($request)),
            fn (Zone $z) => (new ZoneResource($z))->resolve(),
        );
    }

    public function store(ZoneRequest $request, Venue $venue): JsonResponse
    {
        Gate::authorize('venue.settings', $venue);

        $zone = $venue->zones()->create($request->validated() + ['organization_id' => $venue->organization_id]);
        Audit::log('zone.created', $zone, null, $zone->only(['name', 'type']));

        return (new ZoneResource($zone->refresh()))->response()->setStatusCode(201);
    }

    public function show(Zone $zone): ZoneResource
    {
        Gate::authorize('hall.view', $zone);

        return new ZoneResource($zone);
    }

    public function update(ZoneRequest $request, Zone $zone): ZoneResource
    {
        Gate::authorize('venue.settings', $zone);
        $before = $zone->only(array_keys($request->validated()));

        $zone->fill($request->validated())->save();

        [$old, $new] = Audit::diff($before, $zone->only(array_keys($request->validated())));
        if ($new !== []) {
            Audit::log('zone.updated', $zone, $old, $new);
        }

        return new ZoneResource($zone->refresh());
    }

    public function destroy(Zone $zone): JsonResponse
    {
        Gate::authorize('venue.settings', $zone);

        $zone->delete(); // tables.zone_id is set to NULL by the FK
        Audit::log('zone.deleted', $zone, $zone->only(['name']), null);

        return response()->json(null, 204);
    }
}
