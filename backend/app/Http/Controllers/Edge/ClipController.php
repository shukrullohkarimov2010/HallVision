<?php

namespace App\Http\Controllers\Edge;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Camera;
use App\Models\Clip;
use App\Models\EdgeDevice;
use App\Models\TableEvent;
use App\Models\Venue;
use App\Services\Clips\ClipStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ClipController extends Controller
{
    public function __construct(private readonly ClipStorage $storage) {}

    /**
     * POST /clips: reserves a clip and hands out a pre-signed PUT. 403 when the venue has clips switched off
     * (privacy) or the plan has no clips. Repeating the call for the same event returns the same clip.
     */
    public function create(Request $request): JsonResponse
    {
        $data = $request->validate([
            'camera_id' => ['required', 'integer'],
            'event_uuid' => ['required', 'uuid'],
            'duration_sec' => ['required', 'integer', 'between:1,120'],
            'faces_blurred' => ['required', 'boolean'],
            'size_bytes' => ['nullable', 'integer', 'between:1,'.config('hallvision.clip_max_bytes')],
        ]);

        /** @var EdgeDevice $device */
        $device = $request->user('edge');
        $camera = Camera::query()->where('edge_device_id', $device->id)->findOrFail($data['camera_id']);
        $venue = Venue::query()->findOrFail($camera->venue_id);

        if (! ClipStorage::enabledFor($venue)) {
            throw new ApiException('forbidden', __('errors.clips_disabled'), 403, ['reason' => 'clips_disabled']);
        }

        $event = TableEvent::query()->where('venue_id', $venue->id)->where('uuid', $data['event_uuid'])->first()
            ?? throw ApiException::validation(__('errors.event_unknown'), ['event_uuid' => [__('errors.event_unknown')]]);

        $clip = DB::transaction(function () use ($data, $camera, $venue, $event): Clip {
            $existing = Clip::query()->where('event_id', $event->id)->where('camera_id', $camera->id)->whereIn('status', ['pending', 'ready'])->lockForUpdate()->first();
            if ($existing !== null) {
                return $existing;
            }

            $clip = Clip::query()->create([
                'venue_id' => $venue->id,
                'event_id' => $event->id,
                'camera_id' => $camera->id,
                'storage_path' => 'pending',
                'duration_sec' => $data['duration_sec'],
                'size_bytes' => $data['size_bytes'] ?? null,
                'faces_blurred' => $data['faces_blurred'],
                'status' => 'pending',
                'expires_at' => now()->addDays(ClipStorage::retentionDays($venue)),
            ]);
            $clip->forceFill(['storage_path' => ClipStorage::path($clip, $clip->organization_id, $venue->id)])->save();
            $event->forceFill(['clip_id' => $clip->id])->save();

            return $clip;
        });

        if ($clip->status === 'ready') { // already uploaded: nothing to send again
            return response()->json(['data' => ['clip_id' => $clip->id, 'status' => 'ready', 'upload_url' => null, 'expires_in' => 0]]);
        }

        $target = $this->storage->uploadTarget($clip);

        return response()->json(['data' => [
            'clip_id' => $clip->id,
            'status' => $clip->status,
            'upload_url' => $target['url'],
            'headers' => (object) $target['headers'],
            'expires_in' => (int) config('hallvision.clip_upload_ttl'),
        ]]);
    }

    /** POST /clips/{id}/complete: the object is verified and the clip becomes `ready`. */
    public function complete(Request $request, int $clip): JsonResponse
    {
        /** @var EdgeDevice $device */
        $device = $request->user('edge');
        $model = Clip::query()->whereIn('camera_id', Camera::query()->where('edge_device_id', $device->id)->select('id'))->find($clip)
            ?? throw ApiException::notFound();

        if ($model->status !== 'ready') {
            $size = $this->storage->verify($model);
            $model->forceFill(['status' => 'ready', 'size_bytes' => $size])->save();
        }

        return response()->json(['data' => ['clip_id' => $model->id, 'status' => $model->status, 'size_bytes' => $model->size_bytes]]);
    }
}
