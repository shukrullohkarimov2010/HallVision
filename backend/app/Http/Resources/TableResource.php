<?php

namespace App\Http\Resources;

use App\Enums\TableStatus;
use App\Models\Table;
use App\Models\TableSession;
use App\Support\Iso;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Table as in docs/03-api.md section 2. `soon_free` / `predicted_free_at` come from the forecast (T27);
 * until then they are false / null (callers may set `additional['forecast']`).
 *
 * @mixin Table
 */
class TableResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $session = $this->relationLoaded('currentSession') ? $this->currentSession : null;

        return [
            'id' => $this->id,
            'venue_id' => $this->venue_id,
            'zone_id' => $this->zone_id,
            'number' => $this->number,
            'seats' => $this->seats,
            'kind' => $this->kind,
            'status' => $this->status->value,
            'status_since' => Iso::format($this->status_since),
            'timer' => $this->timer($session),
            'session' => $session ? [
                'id' => $session->id,
                'seated_at' => Iso::format($session->seated_at),
                'guests' => $session->guests_peak,
                'first_service_at' => Iso::format($session->first_service_at),
            ] : null,
            'soon_free' => (bool) ($this->additional['soon_free'] ?? false),
            'predicted_free_at' => $this->additional['predicted_free_at'] ?? null,
            'layout' => $this->layout,
            'is_active' => $this->is_active,
        ];
    }

    /** @return array<string, mixed>|null */
    private function timer(?TableSession $session): ?array
    {
        $thresholds = $this->relationLoaded('venue') ? ($this->venue->settings['thresholds'] ?? []) : [];

        [$type, $started, $threshold] = match ($this->status) {
            TableStatus::Seated, TableStatus::Waiting => ['wait', $session->seated_at ?? $this->status_since, $thresholds['wait_threshold_sec'] ?? 300],
            TableStatus::Serving => ['stay', $session->seated_at ?? $this->status_since, $thresholds['long_stay_sec'] ?? 5400],
            TableStatus::Cleaning => ['cleaning', $session->cleaning_started_at ?? $this->status_since, $thresholds['cleaning_sla_sec'] ?? 600],
            default => [null, null, null],
        };

        if ($type === null || $started === null) {
            return null;
        }

        return [
            'type' => $type,
            'started_at' => Iso::format($started),
            'threshold_sec' => $threshold,
            'elapsed_sec' => max(0, (int) $started->diffInSeconds(now(), true)),
        ];
    }
}
