<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\TableResource;
use App\Models\Table;
use App\Models\Venue;
use App\Services\Analytics\QueueEstimator;
use App\Services\Forecast\ForecastClient;
use App\Services\Tables\HallSnapshot;
use App\Support\Iso;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class HallController extends Controller
{
    /**
     * GET /venues/{id}/hall-state: the one call that draws the hall map (docs/03 section 6).
     * `queue` comes from people-flow analytics (T24), `next_free` and the `soon_free` / `predicted_free_at` of the
     * tables from the forecast (T27, cached for 30 s; null / false when the plan has no `forecast` feature).
     */
    public function state(Venue $venue, QueueEstimator $queue, ForecastClient $forecastClient): JsonResponse
    {
        Gate::authorize('hall.view', $venue);

        $tables = HallSnapshot::tables($venue);
        $summary = HallSnapshot::summary($tables);
        $forecast = $forecastClient->tables($venue);

        return response()->json(['data' => [
            'tables' => $tables->map(fn (Table $t) => (new TableResource($t))->withForecast($forecast->overlay($t->id, $t->status->value))->resolve())->values(),
            'summary' => $summary,
            'queue' => $queue->estimate($venue, $summary['free'], $forecast->soonFreeCount()),
            'next_free' => $forecast->nextFree,
            'devices' => HallSnapshot::devices($venue),
            'server_time' => Iso::format(now()),
        ]]);
    }
}
