<?php

namespace App\Listeners;

use App\Enums\CommandType;
use App\Enums\EventType;
use App\Events\TableTransitioned;
use App\Models\Camera;
use App\Models\EdgeDevice;
use App\Models\Table;
use App\Models\TableEvent;
use App\Models\TableRoi;
use App\Models\Venue;
use App\Services\Clips\ClipStorage;
use App\Services\Edge\CommandQueue;
use App\Services\Edge\ConfigBuilder;
use App\Services\Tables\TableFsmState;
use App\Support\Tenant;
use Carbon\CarbonImmutable;

/**
 * docs/06 #3: a wait that exceeds the threshold asks the camera of the table for a clip around the event.
 * Replayed history (`live = false`) never records clips.
 */
class QueueClipCapture
{
    public function __construct(private readonly CommandQueue $commands) {}

    public function handle(TableTransitioned $e): void
    {
        if (! $e->live) {
            return;
        }

        Tenant::runAs($e->organizationId, function () use ($e): void {
            $events = TableEvent::query()->whereIn('id', $e->eventIds)->where('type', EventType::TableWaitExceeded->value)->get();
            foreach ($events as $event) {
                $this->capture($event);
            }
        });
    }

    private function capture(TableEvent $event): void
    {
        $venue = Venue::query()->find($event->venue_id);
        $table = $event->table_id ? Table::query()->find($event->table_id) : null;
        if ($venue === null || $table === null || ! ClipStorage::enabledFor($venue)) {
            return;
        }

        // The camera that saw the guests: the one that produced the event, else the first camera with a ROI of the table.
        $cameraId = $event->camera_id ?? TableRoi::query()->where('table_id', $table->id)->where('is_active', true)
            ->whereHas('camera')->orderBy('id')->value('camera_id');
        if ($cameraId === null) {
            return;
        }

        $camera = Camera::query()->find($cameraId);
        $device = $camera ? EdgeDevice::query()->find($camera->edge_device_id) : null;
        if ($device === null) {
            return;
        }

        $this->commands->enqueue($device, CommandType::CaptureClip, [
            'camera_id' => $camera->id,
            'event_uuid' => $event->uuid,
            'occurred_at' => TableFsmState::iso(CarbonImmutable::instance($event->occurred_at)),
            'pre_sec' => ConfigBuilder::CLIP_PRE_SEC,
            'post_sec' => ConfigBuilder::CLIP_POST_SEC,
        ]);
    }
}
