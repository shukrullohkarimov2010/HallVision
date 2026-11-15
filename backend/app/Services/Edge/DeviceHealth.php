<?php

namespace App\Services\Edge;

use App\Enums\CameraStatus;
use App\Enums\EdgeDeviceStatus;
use App\Enums\EventSource;
use App\Enums\EventType;
use App\Events\EdgeHealthChanged;
use App\Models\Camera;
use App\Models\EdgeCommand;
use App\Models\EdgeDevice;
use App\Models\TableEvent;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Device and camera liveness (docs/03 heartbeat, docs/06 section 1 #9, docs/01 `devices:check-offline`).
 * Status changes write `device.*` / `camera.*` events and raise EdgeHealthChanged after the commit.
 */
final class DeviceHealth
{
    /** A device without a heartbeat for this long is offline (docs/08: "5+ минут"). */
    public const OFFLINE_AFTER_SECONDS = 300;

    /** The clock of the device differs from the server by more than this: warning in the dashboard. */
    public const CLOCK_SKEW_ALERT_MS = 5000;

    /** Heartbeat fields kept in `edge_devices.metrics` (besides activation info). */
    private const METRIC_KEYS = ['uptime_sec', 'cpu_pct', 'mem_pct', 'gpu_pct', 'temp_c', 'disk_free_gb', 'outbox_size'];

    /**
     * @param  array<string, mixed>  $data  validated heartbeat body
     * @return array{config_version: int, commands_pending: int}
     */
    public function recordHeartbeat(EdgeDevice $device, array $data, ?string $ip, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        /** @var list<int> $eventIds */
        $eventIds = [];

        DB::transaction(function () use ($device, $data, $ip, $now, &$eventIds): void {
            $device = EdgeDevice::query()->whereKey($device->id)->lockForUpdate()->firstOrFail();
            $was = $device->status;

            $metrics = $device->metrics ?? [];
            foreach (self::METRIC_KEYS as $key) {
                if (array_key_exists($key, $data)) {
                    $metrics[$key] = $data[$key];
                }
            }
            $skew = isset($data['clock_skew_ms']) ? (int) $data['clock_skew_ms'] : null;
            $metrics['clock_skew_alert'] = $skew !== null && abs($skew) > self::CLOCK_SKEW_ALERT_MS;
            $metrics['cameras'] = array_map(fn (array $c) => array_intersect_key($c, array_flip(['id', 'status', 'fps', 'last_frame_at', 'latency_ms'])), $data['cameras'] ?? []);

            $device->forceFill([
                'status' => EdgeDeviceStatus::Online,
                'last_heartbeat_at' => $now,
                'agent_version' => $data['agent_version'] ?? $device->agent_version,
                'model_version' => $data['model_version'] ?? $device->model_version,
                'last_seen_clock_skew_ms' => $skew,
                'ip' => $ip ?? $device->ip,
                'metrics' => $metrics,
            ])->save();

            if ($was !== EdgeDeviceStatus::Online) { // first heartbeat (pending) or back from offline
                $eventIds[] = $this->event($device, EventType::DeviceOnline, null, $now, [
                    'device_id' => $device->id, 'name' => $device->name, 'was' => $was->value,
                ])->id;
            }

            $cameras = Camera::query()->where('edge_device_id', $device->id)->get()->keyBy('id');
            foreach ($data['cameras'] ?? [] as $report) {
                $camera = $cameras->get((int) $report['id']);
                if ($camera === null) {
                    continue; // unknown or deleted camera: ignore, the agent will get the new config
                }
                $last = isset($report['last_frame_at']) ? CarbonImmutable::parse($report['last_frame_at'])->utc() : null;
                $id = $this->setCameraStatus($camera, CameraStatus::from($report['status']), $last, $now, dispatch: false);
                if ($id !== null) {
                    $eventIds[] = $id;
                }
            }
        });

        $device->refresh();
        foreach ($eventIds as $id) { // after the commit
            $this->raise($device, $id);
        }

        return [
            'config_version' => $device->config_version,
            'commands_pending' => EdgeCommand::query()->where('edge_device_id', $device->id)->where('status', 'pending')->count(),
        ];
    }

    /**
     * Sets a camera status; writes camera.online / camera.offline on a real change. Returns the event id or null.
     * Callers inside a transaction pass `dispatch: false` and call raise() once it has committed.
     */
    public function setCameraStatus(Camera $camera, CameraStatus $status, ?CarbonImmutable $lastFrameAt, ?CarbonImmutable $now = null, bool $dispatch = true): ?int
    {
        $now ??= CarbonImmutable::now();
        $was = $camera->status;
        $camera->forceFill(array_filter([
            'status' => $status,
            'last_frame_at' => $lastFrameAt,
        ], fn ($v) => $v !== null))->save();

        $up = [CameraStatus::Online, CameraStatus::Degraded];
        $type = match (true) {
            $status === CameraStatus::Offline && $was !== CameraStatus::Offline => EventType::CameraOffline,
            in_array($status, $up, true) && in_array($was, [CameraStatus::Offline, CameraStatus::Unknown], true) => EventType::CameraOnline,
            default => null,
        };
        if ($type === null) {
            return null;
        }

        $event = $this->event($camera, $type, $camera->id, $now, [
            'camera_id' => $camera->id, 'name' => $camera->name, 'device_id' => $camera->edge_device_id, 'was' => $was->value,
        ]);
        $device = Tenant::withoutScope(fn () => EdgeDevice::query()->find($camera->edge_device_id)); // callers may have no tenant
        if ($dispatch && $device !== null) {
            $this->raise($device, $event->id);
        }

        return $event->id;
    }

    /**
     * Minute job: devices silent for 5 minutes go offline (their cameras become `unknown`); online devices whose
     * camera has not delivered a frame for 5 minutes mark that camera offline.
     *
     * @return array{devices: int, cameras: int}
     */
    public function checkOffline(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $cutoff = $now->subSeconds(self::OFFLINE_AFTER_SECONDS);
        $stats = ['devices' => 0, 'cameras' => 0];

        Tenant::withoutScope(function () use ($now, $cutoff, &$stats): void {
            EdgeDevice::query()
                ->where('status', EdgeDeviceStatus::Online->value)
                ->where('last_heartbeat_at', '<', $cutoff)
                ->pluck('id')
                ->each(function (int $id) use ($now, $cutoff, &$stats): void {
                    $raise = null;
                    DB::transaction(function () use ($id, $now, $cutoff, &$stats, &$raise): void {
                        $device = EdgeDevice::query()->whereKey($id)->lockForUpdate()->first();
                        if ($device === null || $device->status !== EdgeDeviceStatus::Online || $device->last_heartbeat_at === null || $device->last_heartbeat_at->gte($cutoff)) {
                            return; // a heartbeat arrived meanwhile
                        }
                        $device->forceFill(['status' => EdgeDeviceStatus::Offline])->save();
                        $minutes = (int) floor($device->last_heartbeat_at->diffInSeconds($now, true) / 60);
                        $event = $this->event($device, EventType::DeviceOffline, null, $now, [
                            'device_id' => $device->id, 'name' => $device->name, 'minutes' => $minutes,
                        ]);
                        Camera::query()->where('edge_device_id', $device->id)->where('status', '!=', CameraStatus::Unknown->value)
                            ->update(['status' => CameraStatus::Unknown->value]); // we do not know, the device is silent
                        $raise = [$device, $event->id];
                        $stats['devices']++;
                    });
                    if ($raise !== null) {
                        $this->raise($raise[0], $raise[1]);
                    }
                });

            Camera::query()
                ->where('status', CameraStatus::Online->value)
                ->whereNotNull('last_frame_at')
                ->where('last_frame_at', '<', $cutoff)
                ->whereHas('edgeDevice', fn ($q) => $q->where('status', EdgeDeviceStatus::Online->value))
                ->get()
                ->each(function (Camera $camera) use ($now, &$stats): void {
                    if ($this->setCameraStatus($camera, CameraStatus::Offline, null, $now) !== null) {
                        $stats['cameras']++;
                    }
                });
        });

        return $stats;
    }

    /** @param  array<string, mixed>  $payload */
    private function event(EdgeDevice|Camera $subject, EventType $type, ?int $cameraId, CarbonImmutable $at, array $payload): TableEvent
    {
        return TableEvent::query()->create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $subject->organization_id,
            'venue_id' => $subject->venue_id,
            'camera_id' => $cameraId,
            'type' => $type,
            'source' => EventSource::System,
            'occurred_at' => $at,
            'payload' => $payload,
        ]);
    }

    /** Tells listeners about a committed liveness change. */
    public function raise(EdgeDevice $device, int $eventId): void
    {
        $event = Tenant::withoutScope(fn () => TableEvent::query()->find($eventId));
        if ($event !== null) {
            EdgeHealthChanged::dispatch($device->organization_id, $device->venue_id, $event->type->value, $eventId, $device->id);
        }
    }
}
