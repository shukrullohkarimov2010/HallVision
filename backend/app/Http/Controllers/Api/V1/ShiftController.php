<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\Shift;
use App\Models\StaffAssignment;
use App\Models\Table;
use App\Models\User;
use App\Models\Venue;
use App\Models\Zone;
use App\Services\Audit;
use App\Support\Iso;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Shifts and assignments (docs/03 section 5). A waiter starts and ends their own shift; managers and hosts do it for
 * other people. Assignments (zones / tables) steer who gets alerts (RecipientResolver).
 */
class ShiftController extends Controller
{
    /** GET /venues/{id}/shifts?active=1&user_id= - staff see everything, a waiter only their own shifts. */
    public function index(Request $request, Venue $venue): JsonResponse
    {
        Gate::authorize('shifts.own', $venue);
        $f = $request->validate(['active' => ['sometimes', 'boolean'], 'user_id' => ['sometimes', 'integer']]);

        $query = Shift::query()
            ->where('venue_id', $venue->id)
            ->with(['user:id,name', 'assignments'])
            ->when($request->boolean('active'), fn ($q) => $q->whereNull('ended_at'))
            ->when(isset($f['user_id']), fn ($q) => $q->where('user_id', $f['user_id']))
            ->orderByDesc('started_at')->orderByDesc('id');

        if (! Gate::allows('shifts.manage', $venue)) {
            $query->where('user_id', $request->user()->id);
        }

        return $this->paginated($query->paginate($this->perPage($request)), fn (Shift $s) => $this->describe($s));
    }

    /** POST /venues/{id}/shifts/start {user_id?} - own shift, or another person's with shifts.manage. */
    public function start(Request $request, Venue $venue): JsonResponse
    {
        Gate::authorize('shifts.own', $venue);
        $data = $request->validate([
            'user_id' => ['sometimes', 'nullable', 'integer'],
        ]);
        $userId = (int) ($data['user_id'] ?? $request->user()->id);

        if ($userId !== $request->user()->id) {
            Gate::authorize('shifts.manage', $venue);
        }

        // Only people who work in this venue can be on shift here.
        $isMember = Membership::query()->where('user_id', $userId)
            ->where(fn ($q) => $q->whereNull('venue_id')->orWhere('venue_id', $venue->id))->exists();
        if (! $isMember || ! User::query()->whereKey($userId)->exists()) {
            throw ApiException::validation(__('errors.shift_user_invalid'), ['user_id' => [__('errors.shift_user_invalid')]]);
        }

        $shift = DB::transaction(function () use ($venue, $userId): Shift {
            $running = Shift::query()->where('venue_id', $venue->id)->where('user_id', $userId)->whereNull('ended_at')->lockForUpdate()->exists();
            if ($running) {
                throw ApiException::conflict(__('errors.shift_already_running'));
            }

            return Shift::query()->create(['venue_id' => $venue->id, 'user_id' => $userId, 'started_at' => now()]);
        });
        Audit::log('shift.started', $shift, null, ['user_id' => $userId, 'venue_id' => $venue->id]);

        return response()->json(['data' => $this->describe($shift->load(['user:id,name', 'assignments']))], 201);
    }

    /** POST /shifts/{id}/end */
    public function end(Request $request, Shift $shift): JsonResponse
    {
        $this->authorizeShift($request, $shift);

        $ended = DB::transaction(function () use ($shift): bool {
            $fresh = Shift::query()->whereKey($shift->id)->lockForUpdate()->firstOrFail();
            if ($fresh->ended_at !== null) {
                return false;
            }
            $fresh->forceFill(['ended_at' => now()])->save();

            return true;
        });
        if (! $ended) {
            throw ApiException::conflict(__('errors.shift_already_ended'));
        }
        Audit::log('shift.ended', $shift, null, ['user_id' => $shift->user_id]);

        return response()->json(['data' => $this->describe($shift->refresh()->load(['user:id,name', 'assignments']))]);
    }

    /**
     * PUT /shifts/{id}/assignments [{"user_id"?,"zone_id"?,"table_id"?}] - the complete set of the shift
     * (an empty array clears it). Only the running shift of the person can be assigned.
     */
    public function assignments(Request $request, Shift $shift): JsonResponse
    {
        Gate::authorize('shifts.manage', $shift);
        if ($shift->ended_at !== null) {
            throw ApiException::conflict(__('errors.shift_already_ended'));
        }

        $items = $request->has('items') ? $request->input('items') : $request->all();
        $request->merge(['items' => is_array($items) && array_is_list($items) ? $items : []]);
        $request->validate([
            'items' => ['present', 'array', 'max:100'],
            'items.*.user_id' => ['sometimes', 'nullable', 'integer', Rule::in([$shift->user_id])],
            'items.*.zone_id' => ['nullable', 'integer', Rule::exists(Zone::class, 'id')->where('venue_id', $shift->venue_id)],
            'items.*.table_id' => ['nullable', 'integer', Rule::exists(Table::class, 'id')->where('venue_id', $shift->venue_id)->whereNull('deleted_at')],
        ]);

        $pairs = [];
        foreach ($request->input('items') as $i => $item) {
            $zone = $item['zone_id'] ?? null;
            $table = $item['table_id'] ?? null;
            if ($zone === null && $table === null) {
                throw ApiException::validation(__('errors.assignment_target_required'), ["items.$i" => [__('errors.assignment_target_required')]]);
            }
            $pairs["$zone:$table"] = [$zone, $table];
        }

        DB::transaction(function () use ($shift, $pairs): void {
            StaffAssignment::query()->where('shift_id', $shift->id)->delete();
            foreach ($pairs as [$zone, $table]) {
                StaffAssignment::query()->create(['shift_id' => $shift->id, 'user_id' => $shift->user_id, 'zone_id' => $zone, 'table_id' => $table]);
            }
        });
        Audit::log('shift.assignments_updated', $shift, null, ['user_id' => $shift->user_id, 'assignments' => array_values($pairs)]);

        return response()->json(['data' => $this->describe($shift->load(['user:id,name', 'assignments']))['assignments']]);
    }

    private function authorizeShift(Request $request, Shift $shift): void
    {
        if ($shift->user_id === $request->user()->id) {
            Gate::authorize('shifts.own', $shift);
        } else {
            Gate::authorize('shifts.manage', $shift);
        }
    }

    /** @return array<string, mixed> */
    private function describe(Shift $s): array
    {
        return [
            'id' => $s->id,
            'venue_id' => $s->venue_id,
            'user' => $s->relationLoaded('user') && $s->user ? ['id' => $s->user->id, 'name' => $s->user->name] : ['id' => $s->user_id, 'name' => null],
            'started_at' => Iso::format($s->started_at),
            'ended_at' => Iso::format($s->ended_at),
            'is_active' => $s->ended_at === null,
            'assignments' => $s->relationLoaded('assignments')
                ? $s->assignments->map(fn (StaffAssignment $a) => ['id' => $a->id, 'user_id' => $a->user_id, 'zone_id' => $a->zone_id, 'table_id' => $a->table_id])->values()->all()
                : [],
        ];
    }
}
