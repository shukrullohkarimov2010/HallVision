<?php

namespace App\Services\Analytics;

use App\Enums\AckAction;
use App\Enums\NotificationStatus;
use App\Enums\Role;
use App\Models\Membership;
use App\Models\MetricsDaily;
use App\Models\MetricsHourly;
use App\Models\Notification;
use App\Models\TableSession;
use App\Models\Venue;
use App\Models\WaiterMetricsDaily;
use App\Support\Stats;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Aggregates sessions, events and flow into metrics_hourly / metrics_daily / waiter_metrics_daily (docs/06 section 5).
 * Every method is idempotent: the rows of the recalculated range are replaced, so running it twice, or rebuilding a
 * period, always gives the same result. All instants are UTC; days (`bucket_date`) are local dates of the venue.
 */
final class RollupService
{
    /** Notification types that are alerts for a waiter (docs/06 section 4). */
    private const ALERT_TYPES = ['wait_exceeded', 'cleaning_exceeded', 'long_stay'];

    /** `rollup:hourly`: the previous and the current hour of the venue. */
    public function recentHours(Venue $venue, ?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now();
        $hour = $now->utc()->startOfHour();
        $this->hourly($venue, $hour->subHour(), $hour->addHour(), $now);
    }

    /**
     * metrics_hourly for the UTC hours in [from, to) (both hour-aligned).
     */
    public function hourly(Venue $venue, CarbonImmutable $from, CarbonImmutable $to, ?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now();
        Tenant::runAs($venue->organization_id, function () use ($venue, $from, $to, $now): void {
            $data = RollupDataset::load($venue, $from, $to, $now);
            $this->writeHourly($venue, $data, $from, $to);
        });
    }

    /**
     * Everything for one local day of the venue: hourly rows of that day, the daily row and the waiter KPI.
     *
     * @param  string  $date  local date Y-m-d
     */
    public function day(Venue $venue, string $date, ?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now();
        $tz = $venue->timezone ?: 'UTC';
        $dayStart = CarbonImmutable::parse($date, $tz)->startOfDay()->utc();
        $dayEnd = CarbonImmutable::parse($date, $tz)->addDay()->startOfDay()->utc();
        // hour-aligned range covering the day (differs from the day itself for zones like +05:45)
        $from = $dayStart->startOfHour();
        $to = $dayEnd->minute > 0 || $dayEnd->second > 0 ? $dayEnd->startOfHour()->addHour() : $dayEnd;

        Tenant::runAs($venue->organization_id, function () use ($venue, $date, $from, $to, $dayStart, $dayEnd, $now): void {
            $data = RollupDataset::load($venue, $from, $to, $now);
            $this->writeHourly($venue, $data, $from, $to);
            $this->writeDaily($venue, $data, $date, $dayStart, $dayEnd);
            $this->writeWaiters($venue, $date, $dayStart, $dayEnd);
        });
    }

    /**
     * `rollup:daily`: yesterday and today (local dates).
     */
    public function recentDays(Venue $venue, ?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now();
        $today = $now->setTimezone($venue->timezone ?: 'UTC');
        $this->day($venue, $today->subDay()->toDateString(), $now);
        $this->day($venue, $today->toDateString(), $now);
    }

    /**
     * `rollup:rebuild`: every local date from..to inclusive (Y-m-d).
     */
    public function rebuild(Venue $venue, string $fromDate, string $toDate, ?CarbonImmutable $now = null): int
    {
        $tz = $venue->timezone ?: 'UTC';
        $cursor = CarbonImmutable::parse($fromDate, $tz)->startOfDay();
        $last = CarbonImmutable::parse($toDate, $tz)->startOfDay();
        $days = 0;
        while ($cursor->lte($last)) {
            $this->day($venue, $cursor->toDateString(), $now);
            $cursor = $cursor->addDay();
            $days++;
        }

        return $days;
    }

    private function writeHourly(Venue $venue, RollupDataset $data, CarbonImmutable $from, CarbonImmutable $to): void
    {
        $rows = [];
        for ($t = $from; $t->lt($to); $t = $t->addHour()) {
            foreach ($data->zones() as $zone) {
                $w = $data->window($zone, $t->getTimestamp(), $t->addHour()->getTimestamp());
                if ($w['has_data']) {
                    $rows[] = $w['row'] + [
                        'organization_id' => $venue->organization_id, 'venue_id' => $venue->id,
                        'zone_id' => $zone, 'bucket_start' => $t->format('Y-m-d H:i:s'),
                    ];
                }
            }
        }

        DB::transaction(function () use ($venue, $from, $to, $rows): void {
            MetricsHourly::query()->where('venue_id', $venue->id)->where('bucket_start', '>=', $from)->where('bucket_start', '<', $to)->delete();
            foreach (array_chunk($rows, 200) as $chunk) {
                MetricsHourly::query()->upsert($chunk, ['venue_id', 'zone_id', 'bucket_start'], array_keys($chunk[0]));
            }
        });
    }

    private function writeDaily(Venue $venue, RollupDataset $data, string $date, CarbonImmutable $dayStart, CarbonImmutable $dayEnd): void
    {
        $rows = [];
        foreach ($data->zones() as $zone) {
            $w = $data->window($zone, $dayStart->getTimestamp(), $dayEnd->getTimestamp());
            if ($w['has_data']) {
                $rows[] = $w['row'] + [
                    'organization_id' => $venue->organization_id, 'venue_id' => $venue->id,
                    'zone_id' => $zone, 'bucket_date' => $date,
                ];
            }
        }

        DB::transaction(function () use ($venue, $date, $rows): void {
            MetricsDaily::query()->where('venue_id', $venue->id)->where('bucket_date', $date)->delete();
            if ($rows !== []) {
                MetricsDaily::query()->upsert($rows, ['venue_id', 'zone_id', 'bucket_date'], array_keys($rows[0]));
            }
        });
    }

    /** waiter_metrics_daily of one local day: alerts, reaction time, served sessions (docs/06 section 5). */
    private function writeWaiters(Venue $venue, string $date, CarbonImmutable $dayStart, CarbonImmutable $dayEnd): void
    {
        $waiterIds = Membership::query()
            ->where('role', Role::Waiter->value)
            ->where(fn ($q) => $q->whereNull('venue_id')->orWhere('venue_id', $venue->id))
            ->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        $notifications = Notification::query()
            ->where('venue_id', $venue->id)
            ->whereIn('user_id', $waiterIds)
            ->whereIn('type', self::ALERT_TYPES)
            ->where('created_at', '>=', $dayStart)->where('created_at', '<', $dayEnd)
            ->get()->groupBy('user_id');

        $sessions = TableSession::query()
            ->where('venue_id', $venue->id)
            ->whereIn('waiter_user_id', $waiterIds)
            ->where('seated_at', '>=', $dayStart)->where('seated_at', '<', $dayEnd)
            ->get(['waiter_user_id'])->countBy('waiter_user_id');

        $rows = [];
        foreach ($waiterIds as $userId) {
            /** @var Collection<int, Notification> $own */
            $own = $notifications->get($userId, collect());
            $first = $own->filter(fn (Notification $n) => ($n->data['kind'] ?? 'alert') === 'alert' && $n->repeat_no === 0);
            $received = $first->filter(fn (Notification $n) => in_array($n->status, [NotificationStatus::Sent, NotificationStatus::Delivered], true) || $n->ack_action !== null);
            $reactions = $first
                ->filter(fn (Notification $n) => in_array($n->ack_action, [AckAction::Accepted, AckAction::OnMyWay], true) && $n->response_seconds !== null)
                ->map(fn (Notification $n) => (int) $n->response_seconds)->values()->all();
            $served = (int) ($sessions[$userId] ?? 0);
            $accepted = $own->filter(fn (Notification $n) => $n->ack_action === AckAction::Accepted)->count();
            $falseAlarms = $own->filter(fn (Notification $n) => $n->ack_action === AckAction::FalseAlarm)->count();

            if ($received->isEmpty() && $accepted === 0 && $falseAlarms === 0 && $served === 0) {
                continue;
            }
            $avg = Stats::mean($reactions);
            $p90 = Stats::percentile($reactions, 0.9);
            $rows[] = [
                'organization_id' => $venue->organization_id, 'venue_id' => $venue->id, 'user_id' => $userId, 'bucket_date' => $date,
                'alerts_received' => $received->count(), 'alerts_accepted' => $accepted,
                'response_avg_sec' => $avg === null ? null : (int) round($avg),
                'response_p90_sec' => $p90 === null ? null : (int) round($p90),
                'sessions_served' => $served, 'false_alarms' => $falseAlarms,
            ];
        }

        DB::transaction(function () use ($venue, $date, $rows): void {
            WaiterMetricsDaily::query()->where('venue_id', $venue->id)->where('bucket_date', $date)->delete();
            if ($rows !== []) {
                WaiterMetricsDaily::query()->upsert($rows, ['venue_id', 'user_id', 'bucket_date'], array_keys($rows[0]));
            }
        });
    }
}
