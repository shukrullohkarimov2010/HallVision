<?php

namespace App\Http\Resources;

use App\Models\Camera;
use App\Services\Edge\SnapshotStorage;
use App\Support\Iso;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Camera */
class CameraResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'venue_id' => $this->venue_id,
            'edge_device_id' => $this->edge_device_id,
            'name' => $this->name,
            'source_type' => $this->source_type,
            'rtsp_url_masked' => $this->source_type === 'rtsp' ? self::maskUrl($this->rtsp_url_encrypted) : null,
            'file_path' => $this->source_type === 'file' ? $this->file_path : null,
            'resolution' => ['w' => $this->resolution_w, 'h' => $this->resolution_h],
            'fps_target' => $this->fps_target,
            'status' => $this->status->value,
            'last_frame_at' => Iso::format($this->last_frame_at),
            'snapshot_url' => app(SnapshotStorage::class)->downloadUrl($this->resource),
            'snapshot_at' => Iso::format($this->snapshot_at),
        ];
    }

    /**
     * `rtsp://user:pass@192.168.1.20:554/stream1?token=x` -> `rtsp://***:***@192.168.1.20:554/...`.
     * Credentials, the path and the query are never returned (they may carry secrets); the full URL only goes to the agent.
     */
    public static function maskUrl(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return 'rtsp://***';
        }

        $auth = isset($parts['user']) ? '***:***@' : '';
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $more = (isset($parts['path']) && $parts['path'] !== '/') || isset($parts['query']) ? '/...' : '';

        return $parts['scheme'].'://'.$auth.$parts['host'].$port.$more;
    }
}
