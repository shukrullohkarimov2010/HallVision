<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\EdgeDeviceStatus;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Venues\EdgeDeviceRequest;
use App\Http\Resources\EdgeDeviceResource;
use App\Models\EdgeDevice;
use App\Models\Venue;
use App\Services\Audit;
use App\Services\Edge\DeviceActivation;
use App\Support\Iso;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class EdgeDeviceController extends Controller
{
    public function __construct(private readonly DeviceActivation $activation) {}

    public function index(Request $request, Venue $venue): JsonResponse
    {
        Gate::authorize('venue.devices', $venue);

        return $this->paginated(
            $venue->edgeDevices()->withCount('cameras')->orderBy('id')->paginate($this->perPage($request)),
            fn (EdgeDevice $d) => (new EdgeDeviceResource($d))->resolve(),
        );
    }

    /** Returns the one-time `activation_code` (8 symbols, TTL 24 h); it cannot be read again. */
    public function store(EdgeDeviceRequest $request, Venue $venue): JsonResponse
    {
        $device = $venue->edgeDevices()->create([
            'organization_id' => $venue->organization_id,
            'name' => $request->string('name')->toString(),
            'status' => EdgeDeviceStatus::Pending,
            'config_version' => 1,
        ]);
        $code = $this->activation->issueCode($device);
        Audit::log('edge_device.created', $device, null, ['name' => $device->name, 'venue_id' => $venue->id]);

        return response()->json(['data' => (new EdgeDeviceResource($device->refresh()))->resolve() + [
            'activation_code' => $code,
            'activation_expires_at' => Iso::format($device->activation_expires_at),
        ]], 201);
    }

    public function show(EdgeDevice $edgeDevice): EdgeDeviceResource
    {
        Gate::authorize('venue.devices', $edgeDevice);

        return new EdgeDeviceResource($edgeDevice->loadCount('cameras'));
    }

    public function update(EdgeDeviceRequest $request, EdgeDevice $edgeDevice): EdgeDeviceResource
    {
        $before = $edgeDevice->only(['name', 'status']);

        if ($request->has('name')) {
            $edgeDevice->name = $request->string('name')->toString();
        }
        if ($request->input('status') === 'disabled') {
            $edgeDevice->status = EdgeDeviceStatus::Disabled;
        } elseif ($request->input('status') === 'enabled' && $edgeDevice->status === EdgeDeviceStatus::Disabled) {
            // Back to "never seen" or "waiting for the next heartbeat".
            $edgeDevice->status = $edgeDevice->token_hash !== null ? EdgeDeviceStatus::Offline : EdgeDeviceStatus::Pending;
        }
        $edgeDevice->save();

        [$old, $new] = Audit::diff(
            ['name' => $before['name'], 'status' => $before['status']->value],
            ['name' => $edgeDevice->name, 'status' => $edgeDevice->status->value],
        );
        if ($new !== []) {
            Audit::log('edge_device.updated', $edgeDevice, $old, $new);
        }

        return new EdgeDeviceResource($edgeDevice->refresh()->loadCount('cameras'));
    }

    public function destroy(EdgeDevice $edgeDevice): JsonResponse
    {
        Gate::authorize('venue.devices', $edgeDevice);

        if ($edgeDevice->cameras()->withTrashed()->exists()) {
            throw ApiException::conflict(__('errors.device_has_cameras'));
        }

        $edgeDevice->delete();
        Audit::log('edge_device.deleted', $edgeDevice, ['name' => $edgeDevice->name], null);

        return response()->json(null, 204);
    }
}
