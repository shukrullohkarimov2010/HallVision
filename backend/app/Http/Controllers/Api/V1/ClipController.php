<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ClipResource;
use App\Models\Clip;
use App\Models\ClipAccessLog;
use App\Models\TableEvent;
use App\Models\Venue;
use App\Services\Audit;
use App\Services\Clips\ClipStorage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Clips of table events (docs/03 section 5). Owner and manager only; every view is logged. */
class ClipController extends Controller
{
    public function __construct(private readonly ClipStorage $storage) {}

    /** GET /venues/{id}/clips?status=&from=&to=&table_id= */
    public function index(Request $request, Venue $venue): JsonResponse
    {
        Gate::authorize('clips.view', $venue);
        $f = $request->validate([
            'status' => ['sometimes', 'in:pending,ready,failed'],
            'table_id' => ['sometimes', 'integer'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
        ]);

        $query = Clip::query()
            ->where('venue_id', $venue->id)
            ->with(['event.table' => fn ($q) => $q->withTrashed()])
            ->when(isset($f['status']), fn (Builder $q) => $q->where('status', $f['status']))
            ->when(isset($f['table_id']), fn (Builder $q) => $q->whereHas('event', fn (Builder $e) => $e->where('table_id', $f['table_id'])))
            ->when(isset($f['from']), fn (Builder $q) => $q->where('created_at', '>=', CarbonImmutable::parse($f['from'], 'UTC')->utc()))
            ->when(isset($f['to']), fn (Builder $q) => $q->where('created_at', '<=', $this->upper($f['to'])))
            ->orderByDesc('created_at')->orderByDesc('id');

        return $this->paginated($query->paginate($this->perPage($request)), fn (Clip $c) => (new ClipResource($c))->resolve());
    }

    /** GET /clips/{id} -> {url, expires_in: 300}; writes clip_access_logs and the audit log. */
    public function show(Request $request, Clip $clip): JsonResponse
    {
        Gate::authorize('clips.view', $clip);

        $venue = Venue::query()->findOrFail($clip->venue_id);
        if (! ClipStorage::enabledFor($venue)) {
            throw new ApiException('forbidden', __('errors.clips_disabled'), 403, ['reason' => 'clips_disabled']);
        }
        if ($clip->status !== 'ready') {
            throw ApiException::conflict(__('errors.clip_not_ready'));
        }

        ClipAccessLog::query()->create([
            'clip_id' => $clip->id,
            'user_id' => $request->user()->id,
            'ip' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            'accessed_at' => now(),
        ]);
        Audit::log('clip.accessed', $clip, null, ['venue_id' => $clip->venue_id, 'event_id' => $clip->event_id]);

        return response()->json(['data' => [
            'url' => $this->storage->downloadUrl($clip),
            'expires_in' => (int) config('hallvision.clip_url_ttl'),
        ]]);
    }

    /** DELETE /clips/{id}: the file goes first, then the row is marked deleted and the event loses its clip. */
    public function destroy(Clip $clip): JsonResponse
    {
        Gate::authorize('clips.view', $clip);

        $this->storage->delete($clip);
        DB::transaction(function () use ($clip): void {
            $clip->forceFill(['deleted_at' => now()])->save();
            TableEvent::query()->where('clip_id', $clip->id)->update(['clip_id' => null]);
        });
        Audit::log('clip.deleted', $clip, ['venue_id' => $clip->venue_id, 'event_id' => $clip->event_id], null);

        return response()->json(null, 204);
    }

    private function upper(string $to): CarbonImmutable
    {
        $d = CarbonImmutable::parse($to, 'UTC')->utc();

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) === 1 ? $d->endOfDay() : $d;
    }
}
