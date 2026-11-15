<?php

namespace App\Services\Clips;

use App\Exceptions\ApiException;
use App\Models\Clip;
use App\Models\Venue;
use App\Services\Billing\PlanLimits;
use App\Services\Edge\SnapshotStorage;
use App\Support\Tenant;
use App\Support\VenueDefaults;
use Illuminate\Contracts\Filesystem\Filesystem;

/**
 * Clip files in object storage (docs/03 sections 5 and 10): the agent uploads to a pre-signed PUT, people watch through
 * a pre-signed GET that lives 5 minutes. Faces are blurred on the device, the server never sees raw video.
 */
final class ClipStorage
{
    public static function disk(): Filesystem
    {
        return SnapshotStorage::disk();
    }

    public static function path(Clip|int $clip, int $organizationId, int $venueId): string
    {
        $id = $clip instanceof Clip ? $clip->id : $clip;

        return "clips/{$organizationId}/{$venueId}/{$id}.mp4";
    }

    /** Whether the venue records clips at all: its privacy switch AND the plan. */
    public static function enabledFor(Venue $venue): bool
    {
        $privacy = ($venue->privacy ?? []) + VenueDefaults::privacy();
        $organization = Tenant::withoutScope(fn () => $venue->organization()->first());

        return (bool) $privacy['clips_enabled'] && $organization !== null && PlanLimits::hasFeature($organization, 'clips');
    }

    public static function retentionDays(Venue $venue): int
    {
        return (int) (($venue->privacy ?? [])['clip_retention_days'] ?? VenueDefaults::privacy()['clip_retention_days']);
    }

    /** @return array{url: string, headers: array<string, mixed>} */
    public function uploadTarget(Clip $clip): array
    {
        $target = self::disk()->temporaryUploadUrl(
            $clip->storage_path,
            now()->addSeconds((int) config('hallvision.clip_upload_ttl')),
            ['ContentType' => 'video/mp4'],
        );

        return ['url' => $target['url'], 'headers' => $target['headers']];
    }

    public function downloadUrl(Clip $clip): string
    {
        return self::disk()->temporaryUrl(
            $clip->storage_path,
            now()->addSeconds((int) config('hallvision.clip_url_ttl')),
            ['ResponseContentType' => 'video/mp4'],
        );
    }

    /** Checks the uploaded object (exists, sane size, MP4) and returns its size in bytes. */
    public function verify(Clip $clip): int
    {
        $disk = self::disk();
        if (! $disk->exists($clip->storage_path)) {
            throw ApiException::validation(__('errors.clip_missing'), ['clip' => [__('errors.clip_missing')]]);
        }

        $size = (int) $disk->size($clip->storage_path);
        $head = '';
        $stream = $disk->readStream($clip->storage_path);
        if (is_resource($stream)) {
            $head = (string) fread($stream, 12);
            fclose($stream);
        }

        // An MP4 starts with a box header: 4 bytes of size, then "ftyp".
        if ($size < 1 || $size > (int) config('hallvision.clip_max_bytes') || substr($head, 4, 4) !== 'ftyp') {
            $disk->delete($clip->storage_path);
            throw ApiException::validation(__('errors.clip_invalid'), ['clip' => [__('errors.clip_invalid')]]);
        }

        return $size;
    }

    public function delete(Clip $clip): void
    {
        self::disk()->delete($clip->storage_path);
    }
}
