<?php

namespace App\Listeners;

use App\Events\Broadcasting\HallSummaryUpdated;
use App\Events\Broadcasting\TableUpdated;
use App\Events\TableTransitioned;
use App\Models\Table;
use App\Models\TableEvent;
use App\Models\Venue;
use App\Services\Forecast\ForecastClient;
use App\Services\Forecast\VenueForecast;
use App\Services\Tables\HallSnapshot;
use App\Support\Tenant;
use Throwable;

/**
 * Pushes a changed table (and the hall counters) to the venue channel. A broken WebSocket server must never break
 * the processing of observations, so every failure is reported and swallowed; clients poll as a fallback (docs/05).
 */
class BroadcastTableTransition
{
    public function __construct(private readonly ForecastClient $forecasts) {}

    public function handle(TableTransitioned $e): void
    {
        try {
            Tenant::runAs($e->organizationId, function () use ($e): void {
                $table = Table::query()->find($e->tableId);
                $venue = Venue::query()->find($e->venueId);
                if ($table === null || $venue === null) {
                    return;
                }

                $forecast = $this->forecast($venue);
                $last = TableEvent::query()->whereIn('id', $e->eventIds)->orderByDesc('occurred_at')->orderByDesc('id')->first();
                TableUpdated::dispatch(
                    $e->organizationId,
                    $e->venueId,
                    HallSnapshot::tablePayload($table, $forecast),
                    $last ? ['type' => $last->type->value, 'id' => $last->id] : null,
                );
                HallSummaryUpdated::dispatch($e->organizationId, $e->venueId, HallSnapshot::summary(HallSnapshot::tables($venue)), $forecast->nextFree);
            });
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** A table changed, so the cached forecast of the venue is stale; a forecast failure never blocks the broadcast. */
    private function forecast(Venue $venue): VenueForecast
    {
        try {
            $this->forecasts->forget($venue->id);

            return $this->forecasts->tables($venue);
        } catch (Throwable $exception) {
            report($exception);

            return VenueForecast::empty();
        }
    }
}
