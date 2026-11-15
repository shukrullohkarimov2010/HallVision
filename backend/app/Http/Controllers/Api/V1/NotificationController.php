<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AckAction;
use App\Enums\EventSource;
use App\Enums\EventType;
use App\Enums\NotificationStatus;
use App\Enums\TableStatus;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\Table;
use App\Models\TableEvent;
use App\Models\TableSession;
use App\Services\Notifications\NotificationPresenter;
use App\Services\Tables\ObservationProcessor;
use App\Services\Tables\TableFsmState;
use App\Services\Tables\TableStateMachine;
use App\Services\Tables\VenueThresholds;
use App\Support\Iso;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The person's own notifications and their acknowledgement (docs/03 section 7). */
class NotificationController extends Controller
{
    public function __construct(private readonly ObservationProcessor $processor, private readonly TableStateMachine $fsm) {}

    /** GET /notifications?unread=1 - own notifications, newest first (suppressed ones are internal and hidden). */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['unread' => ['sometimes', 'boolean']]);

        $query = Notification::query()
            ->where('user_id', $request->user()->id)
            ->where('status', '!=', NotificationStatus::Suppressed->value)
            ->when($request->boolean('unread'), fn ($q) => $q->whereNull('acknowledged_at')->whereNull('data->resolved_at'))
            ->orderByDesc('created_at')->orderByDesc('repeat_no');

        return $this->paginated($query->paginate($this->perPage($request)), fn (Notification $n) => NotificationPresenter::toArray($n));
    }

    /**
     * POST /notifications/{id}/ack {"action": "accepted|on_my_way|false_alarm"}:
     * accepted - the table is taken (service started, waiter recorded, repeats stop);
     * on_my_way - repeats for this person pause for 120 s;
     * false_alarm - the event and the session are flagged, repeats stop. A second acknowledgement is 409.
     */
    public function ack(Request $request, string $notification): JsonResponse
    {
        $data = $request->validate(['action' => ['required', 'in:accepted,on_my_way,false_alarm']]);
        $user = $request->user();
        $action = AckAction::from($data['action']);
        $now = CarbonImmutable::now();

        $row = DB::transaction(function () use ($notification, $user, $action, $now): Notification {
            $row = Notification::query()->whereKey($notification)->where('user_id', $user->id)->lockForUpdate()->first()
                ?? throw ApiException::notFound(); // somebody else's notification looks like a missing one
            if ($row->acknowledged_at !== null) {
                throw ApiException::conflict(__('errors.notification_already_acknowledged'));
            }

            $since = $row->sent_at ?? $row->created_at;
            $row->forceFill([
                'acknowledged_at' => $now,
                'ack_action' => $action,
                'response_seconds' => $since ? max(0, (int) round(CarbonImmutable::instance($since)->diffInSeconds($now, true))) : null,
            ])->save();

            return $row;
        });

        if ($row->table_id !== null) {
            match ($action) {
                AckAction::Accepted => $this->accept($row, $user->id, $now),
                AckAction::FalseAlarm => $this->falseAlarm($row),
                AckAction::OnMyWay => null,
            };
            $this->recordAck($row, $user->id, $now);
        }

        return response()->json(['data' => [
            'id' => $row->id,
            'acknowledged_at' => Iso::format($row->acknowledged_at),
            'ack_action' => $row->ack_action?->value,
            'response_seconds' => $row->response_seconds,
        ]]);
    }

    /** "Принял": the service-started logic for seated/waiting tables; otherwise the waiter is just recorded. */
    private function accept(Notification $row, int $userId, CarbonImmutable $now): void
    {
        $table = Table::query()->find($row->table_id);
        if ($table === null) {
            return;
        }

        if (in_array($table->status, [TableStatus::Seated, TableStatus::Waiting], true)) {
            $this->processor->run($table->id, fn (TableFsmState $state, VenueThresholds $th): array => [[$this->fsm->serviceStarted($state, $now, $userId), true]]);

            return;
        }

        if ($table->current_session_id !== null) {
            TableSession::query()->whereKey($table->current_session_id)->whereNull('waiter_user_id')->update(['waiter_user_id' => $userId]);
        }
    }

    /** "Ложная тревога": flags on the event and the session for later model training and analytics. */
    private function falseAlarm(Notification $row): void
    {
        $event = $row->event_id ? TableEvent::query()->find($row->event_id) : null;
        if ($event !== null) {
            $event->forceFill(['payload' => ($event->payload ?? []) + ['false_alarm' => true]])->save();
        }

        $sessionId = $event->session_id ?? Table::query()->whereKey($row->table_id)->value('current_session_id');
        $session = $sessionId ? TableSession::query()->find($sessionId) : null;
        if ($session !== null) {
            $session->forceFill(['flags' => ($session->flags ?? []) + ['false_alarm' => true]])->save();
        }
    }

    /** `notification.ack` in the event feed: who reacted, how and how fast (waiter KPIs read it). */
    private function recordAck(Notification $row, int $userId, CarbonImmutable $now): void
    {
        TableEvent::query()->create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $row->organization_id,
            'venue_id' => $row->venue_id,
            'table_id' => $row->table_id,
            'session_id' => Table::query()->whereKey($row->table_id)->value('current_session_id'),
            'type' => EventType::NotificationAck,
            'source' => EventSource::App,
            'user_id' => $userId,
            'occurred_at' => $now,
            'payload' => [
                'notification_id' => $row->id,
                'notification_type' => $row->type,
                'action' => $row->ack_action?->value,
                'response_seconds' => $row->response_seconds,
            ],
        ]);
    }
}
