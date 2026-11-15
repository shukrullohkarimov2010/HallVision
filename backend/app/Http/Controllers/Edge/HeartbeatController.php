<?php

namespace App\Http\Controllers\Edge;

use App\Http\Controllers\Controller;
use App\Models\EdgeDevice;
use App\Services\Edge\DeviceHealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HeartbeatController extends Controller
{
    public function __construct(private readonly DeviceHealth $health) {}

    /** POST /heartbeat (every 30 s): metrics, camera states -> {config_version, commands_pending}. */
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'agent_version' => ['nullable', 'string', 'max:32'],
            'model_version' => ['nullable', 'string', 'max:32'],
            'uptime_sec' => ['nullable', 'integer', 'min:0'],
            'cpu_pct' => ['nullable', 'numeric', 'between:0,100'],
            'mem_pct' => ['nullable', 'numeric', 'between:0,100'],
            'gpu_pct' => ['nullable', 'numeric', 'between:0,100'],
            'temp_c' => ['nullable', 'numeric', 'between:-50,150'],
            'disk_free_gb' => ['nullable', 'numeric', 'min:0'],
            'outbox_size' => ['nullable', 'integer', 'min:0'],
            'clock_skew_ms' => ['nullable', 'integer'],
            'cameras' => ['nullable', 'array', 'max:50'],
            'cameras.*.id' => ['required', 'integer'],
            'cameras.*.status' => ['required', 'in:unknown,online,offline,degraded'],
            'cameras.*.fps' => ['nullable', 'numeric', 'min:0'],
            'cameras.*.last_frame_at' => ['nullable', 'date'],
            'cameras.*.latency_ms' => ['nullable', 'integer', 'min:0'],
        ]);

        /** @var EdgeDevice $device */
        $device = $request->user('edge');

        return response()->json(['data' => $this->health->recordHeartbeat($device, $data, $request->ip())]);
    }
}
