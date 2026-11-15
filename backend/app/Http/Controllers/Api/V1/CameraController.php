<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\CommandType;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Venues\CameraRequest;
use App\Http\Resources\CameraResource;
use App\Models\Camera;
use App\Models\EdgeDevice;
use App\Models\Organization;
use App\Models\Venue;
use App\Services\Audit;
use App\Services\Billing\PlanLimits;
use App\Services\Edge\CommandQueue;
use App\Services\Edge\ConfigVersion;
use App\Services\Edge\SnapshotStorage;
use App\Support\Iso;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class CameraController extends Controller
{
    public function __construct(private readonly CommandQueue $commands, private readonly SnapshotStorage $snapshots) {}

    public function index(Request $request, Venue $venue): JsonResponse
    {
        Gate::authorize('venue.devices', $venue);

        $query = $venue->cameras()
            ->when($request->query('edge_device_id'), fn ($q, $id) => $q->where('edge_device_id', $id))
            ->orderBy('id');

        return $this->paginated($query->paginate($this->perPage($request)), fn (Camera $c) => (new CameraResource($c))->resolve());
    }

    public function store(CameraRequest $request, Venue $venue): JsonResponse
    {
        PlanLimits::check(Organization::query()->findOrFail($venue->organization_id), 'max_cameras');

        $camera = $venue->cameras()->create($this->attributes($request) + [
            'organization_id' => $venue->organization_id,
            'edge_device_id' => (int) $request->input('edge_device_id'),
        ]);
        ConfigVersion::bumpDevice($camera->edge_device_id);
        Audit::log('camera.created', $camera, null, $this->auditable($camera));

        return (new CameraResource($camera->refresh()))->response()->setStatusCode(201);
    }

    public function show(Camera $camera): CameraResource
    {
        Gate::authorize('venue.devices', $camera);

        return new CameraResource($camera);
    }

    public function update(CameraRequest $request, Camera $camera): CameraResource
    {
        $before = $this->auditable($camera);
        $oldDevice = $camera->edge_device_id;

        $camera->fill($this->attributes($request, $camera));
        if ($request->has('edge_device_id')) {
            $camera->edge_device_id = (int) $request->input('edge_device_id');
        }
        $rtspChanged = $camera->isDirty('rtsp_url_encrypted');
        $camera->save();

        [$old, $new] = Audit::diff($before, $this->auditable($camera) + ($rtspChanged ? ['rtsp_url_changed' => true] : []));
        if ($new !== []) {
            Audit::log('camera.updated', $camera, $old, $new);
            ConfigVersion::bumpDevice($camera->edge_device_id);
            if ($oldDevice !== $camera->edge_device_id) {
                ConfigVersion::bumpDevice($oldDevice); // the previous device must drop the camera
            }
        }

        return new CameraResource($camera->refresh());
    }

    public function destroy(Camera $camera): JsonResponse
    {
        Gate::authorize('venue.devices', $camera);

        DB::transaction(function () use ($camera): void {
            $camera->rois()->delete();
            $camera->areas()->delete();
            $camera->delete();
        });
        ConfigVersion::bumpDevice($camera->edge_device_id);
        Audit::log('camera.deleted', $camera, $this->auditable($camera), null);

        return response()->json(null, 204);
    }

    /** POST /cameras/{id}/snapshot: asks the agent for a fresh frame (202 + the queued command). */
    public function requestSnapshot(Camera $camera): JsonResponse
    {
        Gate::authorize('venue.devices', $camera);

        return $this->queue($camera, CommandType::Snapshot);
    }

    /** GET /cameras/{id}/snapshot: pre-signed GET (5 min) of the last snapshot. */
    public function snapshot(Camera $camera): JsonResponse
    {
        Gate::authorize('venue.devices', $camera);

        $url = $this->snapshots->downloadUrl($camera);
        if ($url === null) {
            throw ApiException::notFound();
        }

        return response()->json(['data' => ['url' => $url, 'taken_at' => Iso::format($camera->snapshot_at)]]);
    }

    /** POST /cameras/{id}/test: the agent opens the stream; the result arrives as camera.online / camera.offline. */
    public function test(Camera $camera): JsonResponse
    {
        Gate::authorize('venue.devices', $camera);

        return $this->queue($camera, CommandType::TestCamera);
    }

    private function queue(Camera $camera, CommandType $type): JsonResponse
    {
        $device = EdgeDevice::query()->findOrFail($camera->edge_device_id);
        $command = $this->commands->enqueue($device, $type, ['camera_id' => $camera->id], request()->user()?->id);

        return response()->json(['data' => [
            'command_id' => $command->id,
            'type' => $command->type->value,
            'status' => $command->status,
        ]], 202);
    }

    /**
     * Writable columns from the request. Switching the source type clears the other source's field.
     *
     * @return array<string, mixed>
     */
    private function attributes(CameraRequest $request, ?Camera $camera = null): array
    {
        $attrs = [];
        foreach (['name', 'fps_target'] as $key) {
            if ($request->has($key)) {
                $attrs[$key] = $request->input($key);
            }
        }

        $type = $request->input('source_type', $camera->source_type ?? 'rtsp');
        if ($request->has('source_type') || $camera === null) {
            $attrs['source_type'] = $type;
        }
        if ($type === 'rtsp') {
            if ($request->filled('rtsp_url')) {
                $attrs['rtsp_url_encrypted'] = $request->input('rtsp_url');
            }
            $attrs['file_path'] = null;
        } else {
            if ($request->filled('file_path')) {
                $attrs['file_path'] = $request->input('file_path');
            }
            $attrs['rtsp_url_encrypted'] = null;
        }

        return $attrs;
    }

    /**
     * Audit payload: never contains the stream URL.
     *
     * @return array<string, mixed>
     */
    private function auditable(Camera $camera): array
    {
        return $camera->only(['name', 'edge_device_id', 'source_type', 'file_path', 'fps_target']);
    }
}
