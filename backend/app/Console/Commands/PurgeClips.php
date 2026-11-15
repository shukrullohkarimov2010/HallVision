<?php

namespace App\Console\Commands;

use App\Models\Clip;
use App\Models\TableEvent;
use App\Models\Venue;
use App\Services\Audit;
use App\Services\Clips\ClipStorage;
use App\Support\Tenant;
use Illuminate\Console\Command;
use Throwable;

/**
 * Hourly: removes clip files and marks rows deleted when (a) `expires_at` has passed, (b) the venue shortened its
 * retention and the clip is older than that, (c) the upload never finished (pending > 6 h, failed > 1 day).
 * The row is marked only after the file is gone, so a storage outage is retried on the next run.
 */
class PurgeClips extends Command
{
    public const STUCK_PENDING_HOURS = 6;

    public const FAILED_KEEP_DAYS = 1;

    protected $signature = 'clips:purge';

    protected $description = 'Delete expired clips from storage';

    public function handle(ClipStorage $storage): int
    {
        $purged = 0;
        $failed = 0;

        Tenant::withoutScope(function () use ($storage, &$purged, &$failed): void {
            $candidates = collect();

            $candidates = $candidates->merge(Clip::query()->where('expires_at', '<', now())->get());

            // The retention of a venue may have been shortened after the clip was recorded.
            Venue::query()->whereIn('id', Clip::query()->select('venue_id')->distinct())->get()->each(function (Venue $venue) use (&$candidates): void {
                $days = ClipStorage::retentionDays($venue);
                $candidates = $candidates->merge(Clip::query()->where('venue_id', $venue->id)->where('created_at', '<', now()->subDays($days))->get());
            });

            $candidates = $candidates->merge(Clip::query()->where('status', 'pending')->where('created_at', '<', now()->subHours(self::STUCK_PENDING_HOURS))->get())
                ->merge(Clip::query()->where('status', 'failed')->where('created_at', '<', now()->subDays(self::FAILED_KEEP_DAYS))->get());

            foreach ($candidates->unique('id') as $clip) {
                try {
                    $storage->delete($clip);
                    $clip->forceFill(['deleted_at' => now()])->save();
                    TableEvent::query()->where('clip_id', $clip->id)->update(['clip_id' => null]);
                    Audit::log('clip.purged', $clip, ['event_id' => $clip->event_id], null, $clip->organization_id);
                    $purged++;
                } catch (Throwable $e) {
                    $failed++;
                    report($e);
                }
            }
        });

        $this->info("purged={$purged} failed={$failed}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
