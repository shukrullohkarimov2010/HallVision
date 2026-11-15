<?php

namespace App\Http\Resources;

use App\Models\Clip;
use App\Support\Iso;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Clip metadata for the list (the file itself is behind GET /clips/{id}). Load `event.table` to avoid N+1.
 *
 * @mixin Clip
 */
class ClipResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $event = $this->relationLoaded('event') ? $this->resource->getRelation('event') : null;
        $table = $event && $event->relationLoaded('table') ? $event->getRelation('table') : null;

        return [
            'id' => $this->id,
            'venue_id' => $this->venue_id,
            'camera_id' => $this->camera_id,
            'event' => $event ? [
                'id' => $event->id,
                'uuid' => $event->uuid,
                'type' => $event->type->value,
                'table_id' => $event->table_id,
                'table_number' => $table?->number,
                'occurred_at' => Iso::millis($event->occurred_at),
            ] : null,
            'duration_sec' => $this->duration_sec,
            'size_bytes' => $this->size_bytes,
            'faces_blurred' => $this->faces_blurred,
            'status' => $this->status,
            'expires_at' => Iso::format($this->expires_at),
            'created_at' => Iso::format($this->created_at),
        ];
    }
}
