<?php

namespace App\Http\Resources;

use App\Models\TableEvent;
use App\Support\Iso;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Event as in docs/03-api.md section 2. Load `table`, `user` and `clip` to avoid N+1.
 *
 * @mixin TableEvent
 */
class EventResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'type' => $this->type->value,
            'table_id' => $this->table_id,
            // getRelation(): `$table` is also the name of a protected Model property
            'table_number' => $this->relationLoaded('table') ? $this->resource->getRelation('table')?->number : null,
            'session_id' => $this->session_id,
            'from_status' => $this->from_status,
            'to_status' => $this->to_status,
            'confidence' => $this->confidence,
            'source' => $this->source->value,
            'user' => $this->relationLoaded('user') && $this->user ? ['id' => $this->user->id, 'name' => $this->user->name] : null,
            'occurred_at' => Iso::millis($this->occurred_at),
            'clip' => $this->relationLoaded('clip') && $this->clip ? ['id' => $this->clip->id, 'status' => $this->clip->status] : null,
            'payload' => (object) ($this->payload ?? []),
        ];
    }
}
