<?php

namespace App\Http\Controllers\Edge;

use App\Enums\CameraStatus;
use App\Enums\CommandType;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Camera;
use App\Models\Clip;
use App\Models\EdgeCommand;
use App\Models\EdgeDevice;
use App\Models\TableEvent;
use App\Services\Edge\DeviceHealth;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CommandController extends Controller
{
    public function __construct(private readonly DeviceHealth $health) {}

    /** Commands older than this are no longer worth executing (a snapshot from an hour ago is useless). */
    public const EXPIRE_AFTER_MINUTES = 60;

    /** A delivered command that was never answered is handed out again after this many seconds. */
    public const REDELIVER_AFTER_SECONDS = 120;

    public const BATCH = 20;

    /** GET /commands -> [{id, type, payload}]; delivered commands become `sent`. */
    public function index(Request $request): JsonResponse
    {
        /** @var EdgeDevice $device */
        $device = $request->user('edge');

        $commands = DB::transaction(function () use ($device) {
            EdgeCommand::query()
                ->where('edge_device_id', $device->id)
                ->whereIn('status', ['pending', 'sent'])
                ->where('created_at', '<', now()->subMinutes(self::EXPIRE_AFTER_MINUTES))
                ->update(['status' => 'failed', 'done_at' => now(), 'result' => json_encode(['error' => 'expired'])]);

            $due = EdgeCommand::query()
                ->where('edge_device_id', $device->id)
                ->where(fn ($q) => $q->where('status', 'pending')
                    ->orWhere(fn ($q2) => $q2->where('status', 'sent')->where('sent_at', '<', now()->subSeconds(self::REDELIVER_AFTER_SECONDS))))
                ->orderBy('id')
                ->limit(self::BATCH)
                ->lockForUpdate()
                ->get();

            if ($due->isNotEmpty()) {
                EdgeCommand::query()->whereIn('id', $due->modelKeys())->update(['status' => 'sent', 'sent_at' => now()]);
            }

            return $due;
        });

        return response()->json(['data' => $commands->map(fn (EdgeCommand $c): array => [
            'id' => $c->id,
            'type' => $c->type->value,
            'payload' => (object) ($c->payload ?? []),
        ])->values()]);
    }

    /** POST /commands/{id}/result {status: done|failed, result?: {}}. Repeating the same result is harmless. */
    public function result(Request $request, int $command): JsonResponse
    {
        /** @var EdgeDevice $device */
        $device = $request->user('edge');
        $data = $request->validate([
            'status' => ['required', 'in:done,failed'],
            'result' => ['nullable', 'array'],
        ]);
        $json = json_encode($data['result'] ?? new \stdClass);
        if ($json === false || strlen($json) > 16384) {
            throw ApiException::validation(__('errors.result_too_large'), ['result' => [__('errors.result_too_large')]]);
        }

        $finished = null;
        $response = DB::transaction(function () use ($device, $command, $data, &$finished) {
            $cmd = EdgeCommand::query()->where('edge_device_id', $device->id)->lockForUpdate()->find($command)
                ?? throw ApiException::notFound();

            if (in_array($cmd->status, ['done', 'failed'], true)) {
                if ($cmd->status === $data['status']) {
                    return response()->json(['data' => ['id' => $cmd->id, 'status' => $cmd->status]]);
                }
                throw ApiException::conflict();
            }

            $cmd->forceFill(['status' => $data['status'], 'result' => $data['result'] ?? [], 'done_at' => now()])->save();
            $finished = $cmd;

            return response()->json(['data' => ['id' => $cmd->id, 'status' => $cmd->status]]);
        });

        if ($finished !== null) {
            $this->applyTestResult($finished, $device);
        }

        return $response;
    }

    /**
     * `test_camera` answers become camera.online / camera.offline (docs/03 section 5). The agent reports
     * `{"online": bool, "resolution": {"w": 1920, "h": 1080}}`; a failed command means the camera is not reachable.
     */
    private function applyTestResult(EdgeCommand $cmd, EdgeDevice $device): void
    {
        if ($cmd->type === CommandType::CaptureClip && $cmd->status === 'failed') {
            $this->failClip($cmd);

            return;
        }
        if ($cmd->type !== CommandType::TestCamera) {
            return;
        }
        $camera = Camera::query()->where('edge_device_id', $device->id)->find((int) ($cmd->payload['camera_id'] ?? 0));
        if ($camera === null) {
            return;
        }

        $online = $cmd->status === 'done' && (bool) ($cmd->result['online'] ?? true);
        $w = (int) ($cmd->result['resolution']['w'] ?? 0);
        $h = (int) ($cmd->result['resolution']['h'] ?? 0);
        if ($online && $w > 0 && $h > 0) {
            $camera->forceFill(['resolution_w' => $w, 'resolution_h' => $h])->save();
        }
        $this->health->setCameraStatus($camera, $online ? CameraStatus::Online : CameraStatus::Offline, $online ? CarbonImmutable::now() : null);
    }

    /** The agent could not record the clip: the reserved clip (if any) becomes `failed` and is purged later. */
    private function failClip(EdgeCommand $cmd): void
    {
        $event = TableEvent::query()->where('uuid', (string) ($cmd->payload['event_uuid'] ?? ''))->first();
        if ($event === null) {
            return;
        }
        Clip::query()->where('event_id', $event->id)->where('status', 'pending')->update(['status' => 'failed']);
    }
}
