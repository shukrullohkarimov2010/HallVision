<?php

namespace App\Http\Resources;

use App\Models\TableSession;
use App\Support\Iso;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Table session with the computed fields of docs/06 section 3. `elapsed_seconds` is the stay so far for an open
 * session and the whole stay (seated -> left) for a finished one.
 *
 * @mixin TableSession
 */
class SessionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $end = $this->left_at ?? $this->closed_at ?? now();

        return [
            'id' => $this->id,
            'venue_id' => $this->venue_id,
            'table_id' => $this->table_id,
            'table_number' => $this->relationLoaded('table') ? $this->resource->getRelation('table')?->number : null,
            'seated_at' => Iso::millis($this->seated_at),
            'first_service_at' => Iso::millis($this->first_service_at),
            'left_at' => Iso::millis($this->left_at),
            'cleaning_started_at' => Iso::millis($this->cleaning_started_at),
            'cleaned_at' => Iso::millis($this->cleaned_at),
            'closed_at' => Iso::millis($this->closed_at),
            'is_open' => $this->closed_at === null,
            'guests_peak' => $this->guests_peak,
            'guests_avg' => $this->guests_avg,
            'wait_seconds' => $this->wait_seconds,
            'service_seconds' => $this->service_seconds,
            'cleaning_seconds' => $this->cleaning_seconds,
            'turnover_seconds' => $this->turnover_seconds,
            'elapsed_seconds' => max(0, (int) $this->seated_at->diffInSeconds($end, true)),
            'waiter' => $this->relationLoaded('waiter') && $this->waiter ? ['id' => $this->waiter->id, 'name' => $this->waiter->name] : null,
            'flags' => (object) ($this->flags ?? []),
            'source' => $this->source,
        ];
    }
}
