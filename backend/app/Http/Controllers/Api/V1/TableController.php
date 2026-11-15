<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\TableStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Venues\BulkLayoutRequest;
use App\Http\Requests\Venues\TableRequest;
use App\Http\Resources\TableResource;
use App\Models\Organization;
use App\Models\Table;
use App\Models\Venue;
use App\Services\Audit;
use App\Services\Billing\PlanLimits;
use App\Services\Edge\ConfigVersion;
use App\Services\Forecast\ForecastClient;
use App\Support\VenueDefaults;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class TableController extends Controller
{
    public function index(Request $request, Venue $venue, ForecastClient $forecastClient): JsonResponse
    {
        Gate::authorize('hall.view', $venue);

        $query = $venue->tables()->with(['currentSession', 'venue'])
            ->when($request->query('zone_id'), fn ($q, $zone) => $q->where('zone_id', $zone))
            ->when($request->query('status'), fn ($q, $status) => $q->whereIn('status', (array) $status))
            ->orderBy('number')->orderBy('id');

        $forecast = $forecastClient->tables($venue);

        return $this->paginated($query->paginate($this->perPage($request)), fn (Table $t) => (new TableResource($t))->withForecast($forecast->overlay($t->id, $t->status->value))->resolve());
    }

    public function store(TableRequest $request, Venue $venue): JsonResponse
    {
        Gate::authorize('venue.tables', $venue);
        PlanLimits::check(Organization::query()->findOrFail($venue->organization_id), 'max_tables');

        $table = $venue->tables()->create($request->validated() + [
            'organization_id' => $venue->organization_id,
            'layout' => VenueDefaults::layout(),
            'status' => TableStatus::Unknown,
            'status_since' => now(),
        ]);
        Audit::log('table.created', $table, null, $table->only(['number', 'seats', 'zone_id']));
        ConfigVersion::bumpVenue($venue->id);

        return (new TableResource($table->refresh()->load(['currentSession', 'venue'])))->response()->setStatusCode(201);
    }

    public function show(Table $table, ForecastClient $forecastClient): TableResource
    {
        Gate::authorize('hall.view', $table);
        $table->load(['currentSession', 'venue']);

        return (new TableResource($table))->withForecast($forecastClient->tables($table->venue)->overlay($table->id, $table->status->value));
    }

    public function update(TableRequest $request, Table $table): TableResource
    {
        Gate::authorize('venue.tables', $table);
        $keys = array_keys($request->validated());
        $before = $table->only($keys);

        $table->fill($request->validated())->save();

        [$old, $new] = Audit::diff($before, $table->only($keys));
        if ($new !== []) {
            Audit::log('table.updated', $table, $old, $new);
            ConfigVersion::bumpVenue($table->venue_id);
        }

        return new TableResource($table->refresh()->load(['currentSession', 'venue']));
    }

    public function destroy(Table $table): JsonResponse
    {
        Gate::authorize('venue.tables', $table);

        $table->delete();
        Audit::log('table.deleted', $table, $table->only(['number']), null);
        ConfigVersion::bumpVenue($table->venue_id);

        return response()->json(null, 204);
    }

    /** Saves the floor plan: positions of many tables at once (one transaction). */
    public function bulkLayout(BulkLayoutRequest $request, Venue $venue, ForecastClient $forecastClient): JsonResponse
    {
        Gate::authorize('venue.tables', $venue);

        DB::transaction(function () use ($request, $venue): void {
            foreach ($request->validated('items') as $item) {
                $venue->tables()->whereKey($item['id'])->update(['layout' => json_encode($item['layout'])]);
            }
        });
        Audit::log('table.layout_updated', $venue, null, ['tables' => count($request->validated('items'))]);

        return $this->index($request, $venue, $forecastClient);
    }
}
