<?php

namespace App\Services\Notifications;

use App\Enums\AckAction;
use App\Enums\CameraStatus;
use App\Enums\EdgeDeviceStatus;
use App\Enums\EventType;
use App\Enums\NotificationChannelType;
use App\Enums\NotificationStatus;
use App\Enums\Role;
use App\Enums\RuleType;
use App\Enums\TableStatus;
use App\Events\Broadcasting\AlertRaised;
use App\Events\Broadcasting\AlertResolved;
use App\Jobs\SendNotification;
use App\Models\Camera;
use App\Models\EdgeDevice;
use App\Models\Notification;
use App\Models\NotificationRule;
use App\Models\Table;
use App\Models\TableEvent;
use App\Models\TableSession;
use App\Models\User;
use App\Models\Venue;
use App\Models\Zone;
use App\Support\Tenant;
use App\Support\WorkingHours;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * Notification rules (docs/06 section 4): alerts for tables and devices, recipients, repeats, escalation, closing,
 * de-duplication, grouping, suppression and the hourly push quota.
 *
 * An alert is a group of `notifications` rows sharing `data.alert_id` (one row per recipient and repeat). It is
 * active until `data.resolved_at` is set, which happens when the table / device leaves the alert state.
 */
final class RuleEngine
{
    /** Pushes per user and hour (a summary counts as one). */
    public const HOURLY_QUOTA = 30;

    /** Three or more alerts of one type for one person within this window become one summary. */
    public const GROUP_WINDOW_SECONDS = 60;

    public const GROUP_MIN = 3;

    /** `on_my_way` stops the repeats for that person for this long. */
    public const ON_MY_WAY_PAUSE_SECONDS = 120;

    public function __construct(private readonly RecipientResolver $resolver) {}

    // ------------------------------------------------------------------ triggers

    /**
     * Events of the state machine (after commit).
     *
     * @param  list<int>  $eventIds
     */
    public function onTableEvents(int $organizationId, int $tableId, array $eventIds, bool $live, ?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now();
        Tenant::withoutScope(function () use ($tableId, $eventIds, $live, $now): void {
            $table = Table::query()->find($tableId);
            $venue = $table ? Venue::query()->find($table->venue_id) : null;
            if ($table === null || $venue === null) {
                return;
            }

            foreach (TableEvent::query()->whereIn('id', $eventIds)->orderBy('occurred_at')->get() as $event) {
                $type = match ($event->type) {
                    EventType::TableWaitExceeded => RuleType::WaitExceeded,
                    EventType::TableLongStay => RuleType::LongStay,
                    default => null,
                };
                if ($type !== null) {
                    $this->open($venue, $type, $table, [], $event, $live, $now);
                }
            }

            $this->closeFinished($table, $now);
        });
    }

    /** device.* / camera.* events. A camera alert waits for the rule threshold (tick); a device alert is immediate. */
    public function onHealthEvent(int $eventId, ?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now();
        Tenant::withoutScope(function () use ($eventId, $now): void {
            $event = TableEvent::query()->find($eventId);
            $venue = $event ? Venue::query()->find($event->venue_id) : null;
            if ($event === null || $venue === null) {
                return;
            }
            $deviceId = (int) ($event->payload['device_id'] ?? 0);

            match ($event->type) {
                EventType::DeviceOffline => $this->open($venue, RuleType::DeviceOffline, null, ['device_id' => $deviceId], $event, true, $now),
                EventType::DeviceOnline => $this->resolveSubject($venue, RuleType::DeviceOffline, 'device_id', $deviceId, $now),
                EventType::CameraOnline => $this->resolveSubject($venue, RuleType::CameraOffline, 'camera_id', (int) $event->camera_id, $now),
                default => null,
            };
        });
    }

    /** Every few seconds (from tables:tick): cleaning SLA, camera offline, repeats, escalations, stale alerts. */
    public function tick(?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now();
        Tenant::withoutScope(function () use ($now): void {
            $this->cleaningAlerts($now);
            $this->cameraAlerts($now);
            $this->repeatsAndEscalations($now);
        });
    }

    // ------------------------------------------------------------------ raising

    /**
     * Opens an alert unless one is already active for the same table/device and type.
     *
     * @param  array<string, int>  $subject  device_id / camera_id for alerts without a table
     */
    public function raise(Venue $venue, RuleType $type, ?Table $table, array $subject, ?TableEvent $event, bool $live, CarbonImmutable $now): int
    {
        return Tenant::withoutScope(fn (): int => $this->open($venue, $type, $table, $subject, $event, $live, $now));
    }

    /** @param  array<string, int>  $subject */
    private function open(Venue $venue, RuleType $type, ?Table $table, array $subject, ?TableEvent $event, bool $live, CarbonImmutable $now): int
    {
        $rule = $this->ruleFor($venue, $type, $table?->zone_id);
        if ($rule === null || $this->activeRows($venue, $type, $table, $subject)->isNotEmpty()) {
            return 0;
        }

        $reason = $this->suppression($venue, $type, $table, $rule, $live, $now);
        $recipients = $this->resolver->resolve($venue, $table, $rule->recipient_roles ?? [], $rule->escalate_roles ?? [])['users'];
        $alertId = (string) Str::uuid();
        $created = [];

        foreach ($recipients as $user) {
            $row = $this->makeRow($venue, $type, $table, $subject, $event, $rule, $user, $alertId, 'alert', 0, $now);
            if ($reason !== null) {
                $this->suppress($row, $reason);
            } else {
                $this->deliverOrGroup($row, $now);
            }
            $created[] = $row;
        }

        if ($reason === null && $created !== []) {
            $this->broadcast(new AlertRaised($venue->organization_id, $venue->id, NotificationPresenter::toArray($created[0])));
        }

        return count($created);
    }

    /** Why an alert must not be pushed right now (docs/06 section 4.2 step 8), or null. */
    private function suppression(Venue $venue, RuleType $type, ?Table $table, NotificationRule $rule, bool $live, CarbonImmutable $now): ?string
    {
        if (! $live) {
            return 'replay';
        }
        if ($type !== RuleType::DeviceOffline) {
            if (! WorkingHours::isOpen($venue->working_hours, $venue->timezone, $now)) {
                return 'outside_working_hours';
            }
            if (WorkingHours::isQuiet($rule->quiet_hours, $venue->timezone, $now)) {
                return 'quiet_hours';
            }
        }
        if ($table !== null) {
            $fresh = Table::query()->find($table->id) ?? $table;
            if ($fresh->status === TableStatus::Unknown) {
                return 'table_unknown';
            }
            if ($fresh->status_locked_until !== null && $fresh->status_locked_until->isAfter($now)) {
                return 'table_locked';
            }
        }

        return null;
    }

    /** Quota and grouping, then the delivery job. */
    private function deliverOrGroup(Notification $row, CarbonImmutable $now): void
    {
        if ($row->channel !== NotificationChannelType::Screen && $this->pushesLastHour($row->user_id, $now, $row->id) >= self::HOURLY_QUOTA) {
            $this->suppress($row, 'quota');

            return;
        }

        if (($row->data['kind'] ?? null) === 'alert' && $row->repeat_no === 0) {
            $recent = Notification::query()
                ->where('user_id', $row->user_id)->where('type', $row->type)->where('id', '!=', $row->id)
                ->where('data->kind', 'alert')->where('repeat_no', 0)
                ->whereIn('status', [NotificationStatus::Queued->value, NotificationStatus::Sent->value, NotificationStatus::Delivered->value, NotificationStatus::Suppressed->value])
                ->where(fn ($q) => $q->where('status', '!=', NotificationStatus::Suppressed->value)->orWhere('error', 'grouped'))
                ->where('created_at', '>=', $now->subSeconds(self::GROUP_WINDOW_SECONDS))
                ->orderBy('created_at')->get();

            if ($recent->count() + 1 >= self::GROUP_MIN) {
                $this->suppress($row, 'grouped');
                $summaryExists = Notification::query()->where('user_id', $row->user_id)->where('type', $row->type)
                    ->where('data->kind', 'summary')->where('created_at', '>=', $now->subSeconds(self::GROUP_WINDOW_SECONDS))->exists();
                if (! $summaryExists) {
                    $this->sendSummary($row, $recent->push($row), $now);
                }

                return;
            }
        }

        SendNotification::dispatch($row->id);
    }

    /** @param  Collection<int, Notification>  $rows */
    private function sendSummary(Notification $template, Collection $rows, CarbonImmutable $now): void
    {
        $user = User::query()->find($template->user_id);
        $locale = $user->locale ?? 'ru';
        $numbers = $rows->map(fn (Notification $n) => $n->data['table_number'] ?? null)->filter()->unique()->values();

        $summary = Notification::query()->create([
            'organization_id' => $template->organization_id,
            'venue_id' => $template->venue_id,
            'user_id' => $template->user_id,
            'rule_id' => $template->rule_id,
            'type' => $template->type,
            'title' => __('notifications.summary.title', [], $locale),
            'body' => mb_substr(__('notifications.summary.body', ['count' => $numbers->count(), 'tables' => $numbers->implode(', ')], $locale), 0, 400),
            'data' => ['kind' => 'summary', 'venue_id' => $template->venue_id, 'type' => $template->type, 'table_ids' => $rows->pluck('table_id')->filter()->values()->all()],
            'channel' => $template->channel,
            'status' => NotificationStatus::Queued,
            'repeat_no' => 0,
            'created_at' => $now,
        ]);

        if ($summary->channel !== NotificationChannelType::Screen && $this->pushesLastHour($summary->user_id, $now, $summary->id) >= self::HOURLY_QUOTA) {
            $this->suppress($summary, 'quota');

            return;
        }
        SendNotification::dispatch($summary->id);
    }

    /** Pushes already counted against the quota in the last hour (the row being decided on excluded). */
    private function pushesLastHour(int $userId, CarbonImmutable $now, string $exceptId): int
    {
        return Notification::query()
            ->where('user_id', $userId)->where('id', '!=', $exceptId)
            ->whereIn('channel', [NotificationChannelType::Fcm->value, NotificationChannelType::Webpush->value])
            ->whereIn('status', [NotificationStatus::Queued->value, NotificationStatus::Sent->value, NotificationStatus::Delivered->value])
            ->where('created_at', '>=', $now->subHour())
            ->count();
    }

    // ------------------------------------------------------------------ clock-driven

    /** cleaning_exceeded: the table has been waiting for cleaning longer than the rule threshold. */
    private function cleaningAlerts(CarbonImmutable $now): void
    {
        $tables = Table::query()->where('status', TableStatus::Cleaning->value)->where('is_active', true)->whereNotNull('status_since')->get();
        foreach ($tables as $table) {
            $venue = Venue::query()->find($table->venue_id);
            $rule = $venue ? $this->ruleFor($venue, RuleType::CleaningExceeded, $table->zone_id) : null;
            if ($venue === null || $rule === null) {
                continue;
            }
            $since = CarbonImmutable::instance($table->status_since);
            if ($since->addSeconds((int) ($rule->threshold_seconds ?? 600))->isAfter($now)) {
                continue;
            }
            $already = Notification::query()->where('table_id', $table->id)->where('type', RuleType::CleaningExceeded->value)
                ->where('created_at', '>=', $since)->exists(); // one alert per cleaning period
            if (! $already) {
                $this->open($venue, RuleType::CleaningExceeded, $table, [], null, true, $now);
            }
        }
    }

    /** camera_offline: still offline `threshold_seconds` after the camera.offline event. */
    private function cameraAlerts(CarbonImmutable $now): void
    {
        foreach (Camera::query()->where('status', CameraStatus::Offline->value)->get() as $camera) {
            $venue = Venue::query()->find($camera->venue_id);
            $rule = $venue ? $this->ruleFor($venue, RuleType::CameraOffline, null) : null;
            $event = TableEvent::query()->where('camera_id', $camera->id)->where('type', EventType::CameraOffline->value)->orderByDesc('occurred_at')->first();
            if ($venue === null || $rule === null || $event === null) {
                continue;
            }
            $since = CarbonImmutable::instance($event->occurred_at);
            if ($since->addSeconds((int) ($rule->threshold_seconds ?? 300))->isAfter($now)) {
                continue;
            }
            $already = Notification::query()->where('type', RuleType::CameraOffline->value)->where('data->camera_id', $camera->id)
                ->where('created_at', '>=', $since)->exists();
            if (! $already) {
                $this->open($venue, RuleType::CameraOffline, null, ['camera_id' => $camera->id], $event, true, $now);
            }
        }
    }

    /** Repeats (step 4), escalation (step 5) and closing of alerts whose state is over (step 6). */
    private function repeatsAndEscalations(CarbonImmutable $now): void
    {
        $rows = Notification::query()
            ->whereIn('data->kind', ['alert', 'escalation'])
            ->whereNull('data->resolved_at')
            ->where('status', '!=', NotificationStatus::Suppressed->value)
            ->where('created_at', '>=', $now->subDay())
            ->get()
            ->groupBy(fn (Notification $n) => (string) ($n->data['alert_id'] ?? ''));

        foreach ($rows as $alertId => $group) {
            if ($alertId === '') {
                continue;
            }
            $first = $group->sortBy('created_at')->first();
            $venue = Venue::query()->find($first->venue_id);
            $rule = $first->rule_id ? NotificationRule::query()->find($first->rule_id) : null;
            if ($venue === null) {
                continue;
            }
            if (! $this->stillInState($first)) {
                $this->close($alertId, $now);

                continue;
            }
            if ($rule === null || ! $rule->is_active) {
                continue;
            }

            $acks = $group->map(fn (Notification $n) => $n->ack_action)->filter();
            if ($acks->contains(AckAction::Accepted) || $acks->contains(AckAction::FalseAlarm)) {
                continue; // somebody took it: no repeats, no escalation
            }

            $type = RuleType::from($first->type);
            $table = $first->table_id ? Table::query()->find($first->table_id) : null;
            $subject = array_filter(['device_id' => $first->data['device_id'] ?? null, 'camera_id' => $first->data['camera_id'] ?? null]);

            if ($rule->repeat_seconds) {
                $alertRows = $group->filter(fn (Notification $n) => ($n->data['kind'] ?? null) === 'alert');
                foreach ($alertRows->groupBy('user_id') as $userRows) {
                    $last = $userRows->sortByDesc('repeat_no')->first();
                    $pausedUntil = $userRows->filter(fn (Notification $n) => $n->ack_action === AckAction::OnMyWay && $n->acknowledged_at !== null)
                        ->map(fn (Notification $n) => CarbonImmutable::instance($n->acknowledged_at)->addSeconds(self::ON_MY_WAY_PAUSE_SECONDS))->max();
                    if ($last->repeat_no >= $rule->max_repeats
                        || CarbonImmutable::instance($last->created_at)->addSeconds($rule->repeat_seconds)->isAfter($now)
                        || ($pausedUntil !== null && $pausedUntil->isAfter($now))) {
                        continue;
                    }
                    $user = User::query()->find($last->user_id);
                    if ($user !== null) {
                        $repeat = $this->makeRow($venue, $type, $table, $subject, null, $rule, $user, $alertId, 'alert', $last->repeat_no + 1, $now);
                        $this->deliverOrGroup($repeat, $now);
                    }
                }
            }

            $escalated = $group->contains(fn (Notification $n) => ($n->data['kind'] ?? null) === 'escalation');
            if ($rule->escalate_after_seconds && ! $escalated
                && CarbonImmutable::instance($first->created_at)->addSeconds($rule->escalate_after_seconds)->lte($now)) {
                foreach ($this->escalationUsers($venue, $rule) as $user) {
                    $row = $this->makeRow($venue, $type, $table, $subject, null, $rule, $user, $alertId, 'escalation', 0, $now);
                    $this->deliverOrGroup($row, $now);
                }
            }
        }
    }

    /** @return Collection<int, User> */
    private function escalationUsers(Venue $venue, NotificationRule $rule): Collection
    {
        $ids = collect($rule->escalate_roles ?? ['manager'])
            ->map(fn ($r) => Role::tryFrom((string) $r))->filter()
            ->flatMap(fn (Role $role) => $this->resolver->usersWithRole($venue, $role))
            ->unique()->values();

        return User::query()->whereIn('id', $ids)->orderBy('id')->get();
    }

    // ------------------------------------------------------------------ closing

    /** Closes the table's active alerts whose state is over (waiting -> serving, guests gone, cleaned ...). */
    public function resolveFinished(Table $table, CarbonImmutable $now): void
    {
        Tenant::withoutScope(fn () => $this->closeFinished($table, $now));
    }

    private function closeFinished(Table $table, CarbonImmutable $now): void
    {
        $alerts = Notification::query()->where('table_id', $table->id)->whereIn('data->kind', ['alert', 'escalation'])
            ->whereNull('data->resolved_at')->get()->groupBy(fn (Notification $n) => (string) ($n->data['alert_id'] ?? ''));
        foreach ($alerts as $alertId => $group) {
            if ($alertId !== '' && ! $this->stillInState($group->first())) {
                $this->close($alertId, $now);
            }
        }
    }

    private function resolveSubject(Venue $venue, RuleType $type, string $key, int $id, CarbonImmutable $now): void
    {
        Notification::query()->where('venue_id', $venue->id)->where('type', $type->value)->where("data->$key", $id)
            ->whereNull('data->resolved_at')->get()
            ->pluck('data.alert_id')->filter()->unique()
            ->each(fn ($alertId) => $this->close((string) $alertId, $now));
    }

    public function resolveAlert(string $alertId, CarbonImmutable $now): void
    {
        Tenant::withoutScope(fn () => $this->close($alertId, $now));
    }

    private function close(string $alertId, CarbonImmutable $now): void
    {
        $rows = Notification::query()->where('data->alert_id', $alertId)->whereNull('data->resolved_at')->get();
        foreach ($rows as $row) {
            $row->forceFill(['data' => ($row->data ?? []) + ['resolved_at' => $now->utc()->format('Y-m-d\TH:i:s\Z')]])->save();
        }
        $first = $rows->sortBy('created_at')->first();
        if ($first !== null) {
            $this->broadcast(new AlertResolved($first->organization_id, $first->venue_id, NotificationPresenter::toArray($first)));
        }
    }

    /** Is the table / device / camera still in the condition the alert is about? */
    private function stillInState(Notification $n): bool
    {
        $type = RuleType::tryFrom($n->type);
        if ($n->table_id !== null) {
            $status = Table::query()->find($n->table_id)?->status; // the enum cast, not the raw string

            return match ($type) {
                RuleType::WaitExceeded => $status === TableStatus::Waiting,
                RuleType::CleaningExceeded => $status === TableStatus::Cleaning,
                RuleType::LongStay => $status === TableStatus::Serving,
                default => false,
            };
        }

        return match ($type) {
            RuleType::DeviceOffline => EdgeDevice::query()->find((int) ($n->data['device_id'] ?? 0))?->status === EdgeDeviceStatus::Offline,
            RuleType::CameraOffline => Camera::query()->find((int) ($n->data['camera_id'] ?? 0))?->status === CameraStatus::Offline,
            default => false,
        };
    }

    // ------------------------------------------------------------------ helpers

    /** The active rule of the type; a rule of the table's zone wins over the venue-wide one. */
    public function ruleFor(Venue $venue, RuleType $type, ?int $zoneId): ?NotificationRule
    {
        $rules = NotificationRule::query()->where('venue_id', $venue->id)->where('type', $type->value)->where('is_active', true)->get();

        return ($zoneId !== null ? $rules->firstWhere('zone_id', $zoneId) : null) ?? $rules->firstWhere('zone_id', null);
    }

    /**
     * Not yet resolved, not suppressed alert rows for the same table / device / camera and type.
     *
     * @param  array<string, int>  $subject
     * @return Collection<int, Notification>
     */
    private function activeRows(Venue $venue, RuleType $type, ?Table $table, array $subject): Collection
    {
        $q = Notification::query()->where('venue_id', $venue->id)->where('type', $type->value)
            ->where('data->kind', 'alert')->whereNull('data->resolved_at')
            ->where('status', '!=', NotificationStatus::Suppressed->value);
        if ($table !== null) {
            $q->where('table_id', $table->id);
        }
        foreach ($subject as $key => $id) {
            $q->where("data->$key", $id);
        }

        return $q->get();
    }

    /** @param  array<string, int>  $subject */
    private function makeRow(Venue $venue, RuleType $type, ?Table $table, array $subject, ?TableEvent $event, NotificationRule $rule, User $user, string $alertId, string $kind, int $repeatNo, CarbonImmutable $now): Notification
    {
        $locale = in_array($user->locale, ['ru', 'tg', 'en'], true) ? $user->locale : 'ru';
        $minutes = $this->minutes($type, $table, $subject, $event, $now);
        $params = [
            'table' => $table->number ?? '',
            'minutes' => $minutes,
            'zone' => $table?->zone_id ? (Zone::query()->whereKey($table->zone_id)->value('name') ?? __('notifications.no_zone', [], $locale)) : __('notifications.no_zone', [], $locale),
            'name' => $this->subjectName($subject),
        ];
        $template = match (true) {
            $kind === 'escalation' => 'escalation',
            $type === RuleType::WaitExceeded && $repeatNo > 0 => 'wait_exceeded_repeat',
            default => $type->value,
        };

        return Notification::query()->create([
            'organization_id' => $venue->organization_id,
            'venue_id' => $venue->id,
            'user_id' => $user->id,
            'event_id' => $event?->id,
            'table_id' => $table?->id,
            'rule_id' => $rule->id,
            'type' => $type->value,
            'title' => mb_substr(__("notifications.$template.title", $params, $locale), 0, 160),
            'body' => mb_substr(__("notifications.$template.body", $params, $locale), 0, 400),
            'data' => array_filter([
                'alert_id' => $alertId,
                'kind' => $kind,
                'table_id' => $table?->id,
                'table_number' => $table?->number,
                'venue_id' => $venue->id,
                'type' => $type->value,
                'deep_link' => $table ? "/waiter/tables/{$table->id}" : "/venues/{$venue->id}/setup",
                'device_id' => $subject['device_id'] ?? null,
                'camera_id' => $subject['camera_id'] ?? null,
            ], fn ($v) => $v !== null),
            'channel' => NotificationSender::primaryChannel($user),
            'status' => NotificationStatus::Queued,
            'repeat_no' => $repeatNo,
            'created_at' => $now,
        ]);
    }

    /** @param  array<string, int>  $subject */
    private function minutes(RuleType $type, ?Table $table, array $subject, ?TableEvent $event, CarbonImmutable $now): int
    {
        $since = null;
        if ($table !== null) {
            $session = $table->current_session_id ? TableSession::query()->find($table->current_session_id) : null;
            $since = match ($type) {
                RuleType::CleaningExceeded => $table->status_since,
                default => $session->seated_at ?? $table->status_since,
            };
        } elseif (isset($subject['device_id'])) {
            if (isset($event?->payload['minutes'])) {
                return (int) $event->payload['minutes'];
            }
            $since = EdgeDevice::query()->whereKey($subject['device_id'])->value('last_heartbeat_at');
        } elseif ($event !== null) {
            $since = $event->occurred_at;
        }

        return $since ? (int) floor(CarbonImmutable::parse($since)->diffInSeconds($now, true) / 60) : 0;
    }

    /** @param  array<string, int>  $subject */
    private function subjectName(array $subject): string
    {
        return match (true) {
            isset($subject['device_id']) => (string) EdgeDevice::query()->whereKey($subject['device_id'])->value('name'),
            isset($subject['camera_id']) => (string) Camera::query()->whereKey($subject['camera_id'])->value('name'),
            default => '',
        };
    }

    private function suppress(Notification $row, string $reason): void
    {
        $row->forceFill(['status' => NotificationStatus::Suppressed, 'error' => $reason])->save();
    }

    private function broadcast(object $event): void
    {
        try {
            event($event);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
