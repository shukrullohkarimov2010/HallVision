<?php

namespace App\Services\Tables;

use App\Enums\EdgeDeviceStatus;
use App\Enums\TableStatus;
use App\Http\Resources\TableResource;
use App\Models\EdgeDevice;
use App\Models\Table;
use App\Models\Venue;
use App\Services\Forecast\VenueForecast;
use Illuminate\Support\Collection;

/** What the hall map needs (docs/03 section 6): used by GET hall-state and by the WebSocket summary event. */
final class HallSnapshot
{
    /** @return Collection<int, Table> active tables with the relations TableResource needs */
    public static function tables(Venue $venue): Collection
    {
        return Table::query()
            ->where('venue_id', $venue->id)
            ->where('is_active', true)
            ->with(['currentSession', 'venue'])
            ->orderBy('number')->orderBy('id')
            ->get();
    }

    /**
     * Counts of active tables per status (every status is present, also with 0).
     *
     * @param  Collection<int, Table>  $tables
     * @return array<string, int>
     */
    public static function summary(Collection $tables): array
    {
        $summary = array_fill_keys(array_map(fn (TableStatus $s) => $s->value, TableStatus::cases()), 0);
        foreach ($tables as $table) {
            $summary[$table->status->value]++;
        }

        return $summary;
    }

    /** @return array{online: int, offline: int} */
    public static function devices(Venue $venue): array
    {
        $rows = EdgeDevice::query()->where('venue_id', $venue->id)
            ->whereIn('status', [EdgeDeviceStatus::Online->value, EdgeDeviceStatus::Offline->value])
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return ['online' => (int) ($rows['online'] ?? 0), 'offline' => (int) ($rows['offline'] ?? 0)];
    }

    /** @return array<string, mixed> one table as in docs/03 section 2 */
    public static function tablePayload(Table $table, ?VenueForecast $forecast = null): array
    {
        $resource = new TableResource($table->loadMissing(['currentSession', 'venue']));

        return ($forecast === null ? $resource : $resource->withForecast($forecast->overlay($table->id, $table->status->value)))->resolve();
    }
}
