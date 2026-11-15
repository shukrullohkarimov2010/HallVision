<?php

namespace App\Services\Analytics;

use App\Models\Camera;
use App\Models\CameraArea;
use App\Models\EdgeDevice;
use App\Models\FlowCount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;

/** Validation and idempotent upsert of the minute buckets sent by POST /edge/v1/flow (docs/03 section 10). */
final class FlowIngest
{
    /** A bucket may not be from the future by more than this, nor older than 72 h (same as observations). */
    public const FUTURE_TOLERANCE_SECONDS = 60;

    public const MAX_AGE_HOURS = 72;

    /**
     * @param  list<mixed>  $items
     * @return array{accepted: int, rejected: list<array{index: int, reason: string}>}
     */
    public function ingest(EdgeDevice $device, array $items): array
    {
        $now = CarbonImmutable::now();
        $rules = [
            'camera_id' => ['required', 'integer'],
            'area_id' => ['nullable', 'integer'],
            'bucket_start' => ['required', 'date'],
            'in' => ['required', 'integer', 'between:0,100000'],
            'out' => ['required', 'integer', 'between:0,100000'],
            'present_avg' => ['nullable', 'numeric', 'between:0,999'],
            'present_max' => ['nullable', 'integer', 'between:0,100000'],
            'queue_avg' => ['nullable', 'numeric', 'between:0,999'],
            'queue_max' => ['nullable', 'integer', 'between:0,100000'],
        ];

        $cameraIds = Camera::query()->where('edge_device_id', $device->id)->pluck('id')->map(fn ($id) => (int) $id)->flip();
        $areaCamera = CameraArea::query()->whereIn('camera_id', $cameraIds->keys())->pluck('camera_id', 'id');

        $rows = [];
        $rejected = [];

        foreach ($items as $index => $item) {
            $reject = function (string $reason) use (&$rejected, $index): void {
                $rejected[] = ['index' => $index, 'reason' => $reason];
            };

            if (! is_array($item) || Validator::make($item, $rules)->fails()) {
                $reject('invalid_payload');

                continue;
            }
            $bucket = CarbonImmutable::parse($item['bucket_start'])->utc()->startOfMinute();
            if ($bucket->gt($now->addSeconds(self::FUTURE_TOLERANCE_SECONDS)) || $bucket->lt($now->subHours(self::MAX_AGE_HOURS))) {
                $reject('invalid_payload');

                continue;
            }
            $cameraId = (int) $item['camera_id'];
            if (! $cameraIds->has($cameraId)) {
                $reject('unknown_camera');

                continue;
            }
            $areaId = ($item['area_id'] ?? null) !== null ? (int) $item['area_id'] : null;
            if ($areaId !== null && (int) ($areaCamera[$areaId] ?? 0) !== $cameraId) {
                $reject('unknown_area');

                continue;
            }

            // The last occurrence of a key inside one request wins (overwrite, never sum).
            $rows[$cameraId.'|'.($areaId ?? 0).'|'.$bucket->getTimestamp()] = [
                'organization_id' => $device->organization_id,
                'venue_id' => $device->venue_id,
                'camera_id' => $cameraId,
                'area_id' => $areaId,
                'bucket_start' => $bucket->format('Y-m-d H:i:s'),
                'in_count' => (int) $item['in'],
                'out_count' => (int) $item['out'],
                'present_avg' => isset($item['present_avg']) ? round((float) $item['present_avg'], 2) : null,
                'present_max' => isset($item['present_max']) ? (int) $item['present_max'] : null,
                'queue_avg' => isset($item['queue_avg']) ? round((float) $item['queue_avg'], 2) : null,
                'queue_max' => isset($item['queue_max']) ? (int) $item['queue_max'] : null,
            ];
        }

        foreach (array_chunk(array_values($rows), 200) as $chunk) {
            FlowCount::query()->upsert(
                $chunk,
                ['camera_id', 'area_id', 'bucket_start'],
                ['venue_id', 'in_count', 'out_count', 'present_avg', 'present_max', 'queue_avg', 'queue_max'],
            );
        }

        return ['accepted' => count($rows), 'rejected' => $rejected];
    }
}
