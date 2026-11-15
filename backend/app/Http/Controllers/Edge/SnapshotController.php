<?php

namespace App\Http\Controllers\Edge;

use App\Http\Controllers\Controller;
use App\Models\Camera;
use App\Models\EdgeDevice;
use App\Services\Edge\SnapshotStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SnapshotController extends Controller
{
    public function __construct(private readonly SnapshotStorage $snapshots) {}

    /** POST /snapshots {camera_id} -> {upload_url, headers} (pre-signed PUT of a JPEG up to 500 KB). */
    public function create(Request $request): JsonResponse
    {
        $camera = $this->camera($request);
        $target = $this->snapshots->uploadTarget($camera);

        return response()->json(['data' => [
            'upload_url' => $target['url'],
            'headers' => (object) $target['headers'],
            'max_bytes' => (int) config('hallvision.snapshot_max_bytes'),
            'expires_in' => (int) config('hallvision.snapshot_upload_ttl'),
        ]]);
    }

    /** POST /snapshots/complete {camera_id}: the object is verified and published to the dashboard. */
    public function complete(Request $request): JsonResponse
    {
        $camera = $this->camera($request);
        $this->snapshots->complete($camera);

        return response()->json(['data' => ['camera_id' => $camera->id, 'snapshot_at' => $camera->snapshot_at?->utc()->format('Y-m-d\TH:i:s\Z')]]);
    }

    /** A device only works with its own cameras; anything else looks like a missing camera. */
    private function camera(Request $request): Camera
    {
        $data = $request->validate(['camera_id' => ['required', 'integer']]);
        /** @var EdgeDevice $device */
        $device = $request->user('edge');

        return Camera::query()->where('edge_device_id', $device->id)->findOrFail($data['camera_id']);
    }
}
