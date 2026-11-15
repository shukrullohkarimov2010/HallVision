<?php

namespace App\Http\Resources;

use App\Models\EdgeDevice;
use App\Support\Iso;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin EdgeDevice */
class EdgeDeviceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'venue_id' => $this->venue_id,
            'name' => $this->name,
            'status' => $this->status->value,
            'agent_version' => $this->agent_version,
            'model_version' => $this->model_version,
            'config_version' => $this->config_version,
            'last_heartbeat_at' => Iso::format($this->last_heartbeat_at),
            'clock_skew_ms' => $this->last_seen_clock_skew_ms,
            'clock_skew_alert' => (bool) ($this->metrics['clock_skew_alert'] ?? false),
            'metrics' => (object) collect($this->metrics ?? [])->only(['uptime_sec', 'cpu_pct', 'mem_pct', 'gpu_pct', 'temp_c', 'disk_free_gb', 'outbox_size', 'cameras'])->all(),
            'activated' => $this->token_hash !== null,
            // The code itself is returned only once, by POST; here only whether a valid one is still waiting.
            'activation_pending' => $this->activation_code_hash !== null && $this->activation_expires_at?->isFuture() === true,
            'activation_expires_at' => $this->activation_code_hash !== null ? Iso::format($this->activation_expires_at) : null,
            'cameras_count' => $this->whenCounted('cameras'),
        ];
    }
}
