<?php

namespace App\Services\Edge;

use App\Exceptions\ApiException;
use App\Models\Camera;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * Camera snapshots in object storage (S3 / MinIO). The agent uploads straight to a pre-signed PUT URL and the
 * dashboard reads through a pre-signed GET URL that lives 5 minutes (docs/03 sections 5 and 10).
 */
final class SnapshotStorage
{
    public static function disk(): Filesystem
    {
        return Storage::disk((string) config('hallvision.media_disk'));
    }

    public static function path(Camera $camera): string
    {
        return "snapshots/{$camera->organization_id}/{$camera->id}.jpg";
    }

    /** @return array{url: string, headers: array<string, mixed>} */
    public function uploadTarget(Camera $camera): array
    {
        $disk = self::disk();
        $target = $disk->temporaryUploadUrl(
            self::path($camera),
            now()->addSeconds((int) config('hallvision.snapshot_upload_ttl')),
            ['ContentType' => 'image/jpeg'],
        );

        return ['url' => $target['url'], 'headers' => $target['headers']];
    }

    public function downloadUrl(Camera $camera): ?string
    {
        if ($camera->snapshot_path === null) {
            return null;
        }

        return self::disk()->temporaryUrl($camera->snapshot_path, now()->addSeconds((int) config('hallvision.snapshot_ttl')));
    }

    /** Verifies the uploaded object (exists, JPEG, <= 500 KB) and records it on the camera. */
    public function complete(Camera $camera): void
    {
        $disk = self::disk();
        $path = self::path($camera);

        if (! $disk->exists($path)) {
            throw ApiException::validation(__('errors.snapshot_missing'), ['camera_id' => [__('errors.snapshot_missing')]]);
        }

        if ($disk->size($path) > (int) config('hallvision.snapshot_max_bytes')) {
            $disk->delete($path);
            throw ApiException::validation(__('errors.snapshot_invalid'), ['camera_id' => [__('errors.snapshot_invalid')]]);
        }
        if (! str_starts_with((string) $disk->get($path), "\xFF\xD8\xFF")) { // JPEG magic bytes
            $disk->delete($path);
            throw ApiException::validation(__('errors.snapshot_invalid'), ['camera_id' => [__('errors.snapshot_invalid')]]);
        }

        $camera->forceFill(['snapshot_path' => $path, 'snapshot_at' => now()])->save();
    }
}
