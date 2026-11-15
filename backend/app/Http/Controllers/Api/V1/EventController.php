<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\EventSource;
use App\Enums\EventType;
use App\Http\Controllers\Controller;
use App\Http\Resources\EventResource;
use App\Http\Resources\SessionResource;
use App\Models\Table;
use App\Models\TableEvent;
use App\Models\TableSession;
use App\Models\User;
use App\Models\Venue;
use App\Support\PermissionMatrix;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Event feed and session history (docs/03 section 6). Waiters only see their own tables (docs/03 section 3). */
class EventController extends Controller
{
    /** GET /venues/{id}/events?type[]=&table_id=&from=&to=&source=&with_clip=1 */
    public function events(Request $request, Venue $venue): JsonResponse
    {
        Gate::authorize('events.view', $venue);
        $f = $request->validate([
            'type' => ['sometimes', 'array'],
            'type.*' => ['string', Rule::enum(EventType::class)],
            'table_id' => ['sometimes', 'integer'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
            'source' => ['sometimes', Rule::enum(EventSource::class)],
            'with_clip' => ['sometimes', 'boolean'],
        ]);

        $query = TableEvent::query()
            ->where('venue_id', $venue->id)
            ->with(['table' => fn ($q) => $q->withTrashed(), 'user:id,name', 'clip:id,status'])
            ->when(isset($f['type']), fn (Builder $q) => $q->whereIn('type', $f['type']))
            ->when(isset($f['table_id']), fn (Builder $q) => $q->where('table_id', $f['table_id']))
            ->when(isset($f['from']), fn (Builder $q) => $q->where('occurred_at', '>=', $this->bound($f['from'], false)))
            ->when(isset($f['to']), fn (Builder $q) => $q->where('occurred_at', '<=', $this->bound($f['to'], true)))
            ->when(isset($f['source']), fn (Builder $q) => $q->where('source', $f['source']))
            ->when($request->boolean('with_clip'), fn (Builder $q) => $q->whereNotNull('clip_id'))
            ->orderByDesc('occurred_at')->orderByDesc('id');

        $this->restrictToOwnTables($query, $request->user(), $venue);

        return $this->paginated($query->paginate($this->perPage($request)), fn (TableEvent $e) => (new EventResource($e))->resolve());
    }

    /** GET /venues/{id}/sessions?from&to&table_id */
    public function venueSessions(Request $request, Venue $venue): JsonResponse
    {
        Gate::authorize('events.view', $venue);

        return $this->sessions($request, $venue, null);
    }

    /** GET /tables/{id}/sessions */
    public function tableSessions(Request $request, Table $table): JsonResponse
    {
        Gate::authorize('events.view', $table);

        return $this->sessions($request, Venue::query()->findOrFail($table->venue_id), $table);
    }

    private function sessions(Request $request, Venue $venue, ?Table $table): JsonResponse
    {
        $f = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
            'table_id' => ['sometimes', 'integer'],
        ]);

        $query = TableSession::query()
            ->where('venue_id', $venue->id)
            ->with(['table' => fn ($q) => $q->withTrashed(), 'waiter:id,name'])
            ->when($table, fn (Builder $q) => $q->where('table_id', $table->id))
            ->when(! $table && isset($f['table_id']), fn (Builder $q) => $q->where('table_id', $f['table_id']))
            ->when(isset($f['from']), fn (Builder $q) => $q->where('seated_at', '>=', $this->bound($f['from'], false)))
            ->when(isset($f['to']), fn (Builder $q) => $q->where('seated_at', '<=', $this->bound($f['to'], true)))
            ->orderByDesc('seated_at')->orderByDesc('id');

        $this->restrictToOwnTables($query, $request->user(), $venue);

        return $this->paginated($query->paginate($this->perPage($request)), fn (TableSession $s) => (new SessionResource($s))->resolve());
    }

    /** A bare date means the whole day, in UTC: `to=2026-11-15` includes everything on the 15th. */
    private function bound(string $value, bool $upper): CarbonImmutable
    {
        $d = CarbonImmutable::parse($value, 'UTC')->utc();

        return $upper && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $d->endOfDay() : $d;
    }

    /**
     * @param  Builder<TableEvent>|Builder<TableSession>  $query
     */
    private function restrictToOwnTables(Builder $query, ?Authenticatable $user, Venue $venue): void
    {
        if ($user instanceof User && PermissionMatrix::isWaiterOnly($user, $venue->id)) {
            $query->whereIn('table_id', PermissionMatrix::ownTableIds($user, $venue->id));
        }
    }
}
