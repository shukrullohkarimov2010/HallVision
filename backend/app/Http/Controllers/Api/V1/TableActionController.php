<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\EventSource;
use App\Enums\EventType;
use App\Enums\TableStatus;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Venues\SetTableStatusRequest;
use App\Http\Resources\TableResource;
use App\Models\Table;
use App\Models\TableEvent;
use App\Services\Audit;
use App\Services\Tables\ObservationProcessor;
use App\Services\Tables\TableFsmState;
use App\Services\Tables\TableStateMachine;
use App\Services\Tables\TransitionResult;
use App\Services\Tables\VenueThresholds;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/** Manual changes of a table: status (UI), "service started" and "cleaned" (waiter app), feedback on a wrong AI status. */
class TableActionController extends Controller
{
    public function __construct(private readonly ObservationProcessor $processor, private readonly TableStateMachine $fsm) {}

    /** PATCH /tables/{id}/status: applied at once, held for manual_hold_sec; the last edit wins (no 409 table_locked). */
    public function setStatus(SetTableStatusRequest $request, Table $table): TableResource
    {
        $target = TableStatus::from($request->string('status')->toString());
        $reason = $request->filled('reason') ? $request->string('reason')->toString() : null;
        $before = $table->status;

        $updated = $this->transition($table, fn (TableFsmState $s, VenueThresholds $th, CarbonImmutable $now) => $this->fsm->manual($s, $target, $now, $th, $request->user()->id, $reason));

        Audit::log('table.status_changed', $updated, ['status' => $before->value], array_filter(['status' => $target->value, 'reason' => $reason], fn ($v) => $v !== null));

        return $this->present($updated);
    }

    /** POST /tables/{id}/service-started: "Принял / Подошёл" - seated|waiting -> serving, source app. */
    public function serviceStarted(Request $request, Table $table): TableResource
    {
        Gate::authorize('table.status', [$table, TableStatus::Serving]);

        return $this->present($this->transition($table, fn (TableFsmState $s, VenueThresholds $th, CarbonImmutable $now) => $this->fsm->serviceStarted($s, $now, $request->user()->id)));
    }

    /** POST /tables/{id}/cleaned: "Убрано" - cleaning -> free, closes the session. */
    public function cleaned(Request $request, Table $table): TableResource
    {
        Gate::authorize('table.status', [$table, TableStatus::Free]);

        return $this->present($this->transition($table, fn (TableFsmState $s, VenueThresholds $th, CarbonImmutable $now) => $this->fsm->cleaned($s, $now, $request->user()->id)));
    }

    /**
     * POST /tables/{id}/feedback: "ИИ ошибся". Stored as a table.status_manual event with payload.feedback=true;
     * it does not change the status.
     */
    public function feedback(Request $request, Table $table): JsonResponse
    {
        Gate::authorize('hall.view', $table);
        $data = $request->validate([
            'kind' => ['required', 'in:wrong_status'],
            'expected_status' => ['required', 'in:'.implode(',', array_map(fn (TableStatus $s) => $s->value, TableStatus::cases()))],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        TableEvent::query()->create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $table->organization_id,
            'venue_id' => $table->venue_id,
            'table_id' => $table->id,
            'session_id' => $table->current_session_id,
            'type' => EventType::TableStatusManual,
            'from_status' => $table->status->value,
            'to_status' => $data['expected_status'],
            'source' => EventSource::Manual,
            'user_id' => $request->user()->id,
            'occurred_at' => CarbonImmutable::now(),
            'payload' => ['feedback' => true, 'kind' => $data['kind'], 'note' => $data['note'] ?? ''],
        ]);

        return response()->json(null, 204);
    }

    /**
     * Runs one state-machine call under the table lock. A refused call (the action does not apply to the current
     * status) is a 409 conflict.
     *
     * @param  Closure(TableFsmState, VenueThresholds, CarbonImmutable): TransitionResult  $call
     */
    private function transition(Table $table, Closure $call): Table
    {
        $applied = false;
        $now = CarbonImmutable::now();

        $updated = $this->processor->run($table->id, function (TableFsmState $state, VenueThresholds $th) use ($call, $now, &$applied): array {
            $result = $call($state, $th, $now);
            $applied = $result->applied;

            return [[$result, true]];
        });

        if ($updated === null) {
            throw ApiException::notFound();
        }
        if (! $applied) {
            throw ApiException::conflict(__('errors.table_action_not_applicable'));
        }

        return $updated;
    }

    private function present(Table $table): TableResource
    {
        return new TableResource($table->load(['currentSession', 'venue']));
    }
}
