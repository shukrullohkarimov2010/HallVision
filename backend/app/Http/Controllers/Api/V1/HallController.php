<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\TableResource;
use App\Models\Table;
use App\Models\Venue;
use App\Services\Analytics\QueueEstimator;
use App\Services\Tables\HallSnapshot;
use App\Support\Iso;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class HallController extends Controller
{
    /**
     * GET /venues/{id}/hall-state: the one call that draws the hall map (docs/03 section 6).
     * `queue` and `next_free` come from people-flow analytics and the forecast (T24, T27); until then they are null.
     */
    public function state(Venue $venue, QueueEstimator $queue): JsonResponse
    {
        Gate::authorize('hall.view', $venue);

        $tables = HallSnapshot::tables($venue);
        $summary = HallSnapshot::summary($tables);

        return response()->json(['data' => [
            'tables' => $tables->map(fn (Table $t) => (new TableResource($t))->resolve())->values(),
            'summary' => $summary,
            'queue' => $queue->estimate($venue, $summary['free'], 0),
            'next_free' => null,
            'devices' => HallSnapshot::devices($venue),
            'server_time' => Iso::format(now()),
        ]]);
    }
}
