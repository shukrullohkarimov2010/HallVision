<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\EdgeDeviceStatus;
use App\Enums\TableStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\TableResource;
use App\Models\EdgeDevice;
use App\Models\Table;
use App\Models\Venue;
use App\Support\Iso;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class HallController extends Controller
{
    /**
     * GET /venues/{id}/hall-state: the one call that draws the hall map (docs/03 section 6).
     * `queue` and `next_free` come from people-flow analytics and the forecast (T24, T27); until then they are null.
     */
    public function state(Venue $venue): JsonResponse
    {
        Gate::authorize('hall.view', $venue);

        $tables = Table::query()
            ->where('venue_id', $venue->id)
            ->where('is_active', true)
            ->with(['currentSession', 'venue'])
            ->orderBy('number')->orderBy('id')
            ->get();

        $summary = array_fill_keys(array_map(fn (TableStatus $s) => $s->value, TableStatus::cases()), 0);
        foreach ($tables as $table) {
            $summary[$table->status->value]++;
        }

        $devices = EdgeDevice::query()->where('venue_id', $venue->id)->whereIn('status', [EdgeDeviceStatus::Online->value, EdgeDeviceStatus::Offline->value])
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return response()->json(['data' => [
            'tables' => $tables->map(fn (Table $t) => (new TableResource($t))->resolve())->values(),
            'summary' => $summary,
            'queue' => null,
            'next_free' => null,
            'devices' => ['online' => (int) ($devices['online'] ?? 0), 'offline' => (int) ($devices['offline'] ?? 0)],
            'server_time' => Iso::format(now()),
        ]]);
    }
}
