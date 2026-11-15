<?php

namespace App\Services\Analytics;

use App\Enums\AckAction;
use App\Models\CameraArea;
use App\Models\FlowCount;
use App\Models\Notification;
use App\Models\Table;
use App\Models\TableSession;
use App\Models\User;
use App\Models\WaiterMetricsDaily;
use App\Support\Iso;
use App\Support\Stats;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Response bodies of the analytics endpoints that need more than the pre-aggregated series (docs/03 section 8):
 * exact percentiles come from the sessions, flow and queue from flow_counts, KPI from waiter_metrics_daily.
 */
final class AnalyticsReports
{
    public function __construct(private readonly MetricsReader $metrics, private readonly QueueEstimator $queue) {}

    /** @return array<string, mixed> */
    public function occupancy(AnalyticsQuery $q): array
    {
        $series = $this->metrics->series($q);
        $peak = null;
        foreach ($series as $p) {
            if ($peak === null || $p['occupancy_avg'] > $peak['occupancy_avg']) {
                $peak = $p;
            }
        }

        return [
            'series' => array_map(fn (array $p) => [
                'bucket' => Iso::format($p['bucket']),
                'occupancy' => $p['occupancy_avg'],
                'occupied_tables' => $p['occupied_tables_avg'],
                'guests_present_max' => $p['guests_present_max'],
            ], $series),
            'peak' => $peak === null ? null : ['bucket' => Iso::format($peak['bucket']), 'occupancy' => $peak['occupancy_avg']],
            'avg_occupancy' => $series === [] ? null : round(array_sum(array_column($series, 'occupancy_avg')) / count($series), 4),
        ];
    }

    /** @return array<string, mixed> */
    public function waiting(AnalyticsQuery $q): array
    {
        $sessions = $this->sessions($q, 'seated_at')->get(['wait_seconds', 'flags']);
        $waits = $sessions->pluck('wait_seconds')->filter(fn ($v) => $v !== null)->map(fn ($v) => (int) $v)->values()->all();
        $exceeded = $sessions->filter(fn ($s) => (bool) (((array) $s->flags)['wait_exceeded'] ?? false))->count();
        $round = fn (?float $v): ?int => $v === null ? null : (int) round($v);

        $reaction = $this->reactionTimes($q);

        return [
            'avg_sec' => $round(Stats::mean($waits)),
            'p50_sec' => $round(Stats::median($waits)),
            'p90_sec' => $round(Stats::percentile($waits, 0.9)),
            'exceeded_share' => $sessions->isEmpty() ? null : round($exceeded / $sessions->count(), 4),
            'exceeded_count' => $exceeded,
            'series' => array_map(fn (array $p) => [
                'bucket' => Iso::format($p['bucket']),
                'avg_sec' => $p['wait_avg_sec'],
                'p90_sec' => $p['wait_p90_sec'],
                'exceeded_count' => $p['wait_exceeded_count'],
                'sessions' => $p['sessions_started'],
            ], $this->metrics->series($q)),
            'reaction' => ['avg_sec' => $round(Stats::mean($reaction)), 'p90_sec' => $round(Stats::percentile($reaction, 0.9))],
        ];
    }

    /** @return array<string, mixed> */
    public function turnover(AnalyticsQuery $q): array
    {
        $sessions = $this->sessions($q, 'closed_at')->get(['table_id', 'service_seconds', 'cleaning_seconds', 'turnover_seconds']);
        $avg = function ($collection, string $field): ?int {
            $values = $collection->pluck($field)->filter(fn ($v) => $v !== null)->map(fn ($v) => (int) $v)->values()->all();

            return ($m = Stats::mean($values)) === null ? null : (int) round($m);
        };

        $tables = Table::withTrashed()->where('venue_id', $q->venue->id)->get(['id', 'number', 'zone_id', 'is_active', 'deleted_at'])->keyBy('id');
        $active = $tables->filter(fn (Table $t) => $t->is_active && $t->deleted_at === null && ($q->zoneId === 0 || (int) $t->zone_id === $q->zoneId))->count();

        $byTable = $sessions->groupBy('table_id')->map(fn ($group, $tableId) => [
            'table_id' => (int) $tableId,
            'number' => $tables[$tableId]->number ?? null,
            'sessions' => $group->count(),
            'avg_stay_sec' => $avg($group, 'service_seconds'),
        ])->sortBy([['sessions', 'desc'], ['number', 'asc']])->values()->all();

        return [
            'sessions' => $sessions->count(),
            'avg_stay_sec' => $avg($sessions, 'service_seconds'),
            'avg_cleaning_sec' => $avg($sessions, 'cleaning_seconds'),
            'avg_idle_sec' => $avg($sessions, 'turnover_seconds'),
            'turns_per_table' => $active === 0 ? 0.0 : round($sessions->count() / $active, 2),
            'by_table' => $byTable,
        ];
    }

    /** @return array<string, mixed> */
    public function flow(AnalyticsQuery $q): array
    {
        $areas = CameraArea::query()->whereHas('camera', fn ($qq) => $qq->where('venue_id', $q->venue->id))->pluck('type', 'id');
        $rows = FlowCount::query()
            ->selectRaw("DATE_FORMAT(bucket_start, '%Y-%m-%d %H:00:00') as h, area_id, SUM(in_count) as in_c, SUM(out_count) as out_c, MAX(present_max) as pm, MAX(queue_max) as qm, SUM(queue_avg) as qa_sum, COUNT(queue_avg) as qa_n")
            ->where('venue_id', $q->venue->id)->whereNotNull('area_id')
            ->where('bucket_start', '>=', $q->fromUtc)->where('bucket_start', '<', $q->toUtc)
            ->groupBy('h', 'area_id')->get();

        $buckets = [];
        $queueSum = 0.0;
        $queueN = 0;
        $queueMax = null;
        foreach ($rows as $r) {
            $type = $areas[$r->getAttribute('area_id')] ?? null;
            $hour = CarbonImmutable::parse((string) $r->getAttribute('h'), 'UTC');
            $key = $this->bucketOf($hour, $q)->getTimestamp();
            $b = $buckets[$key] ?? ['in' => 0, 'out' => 0, 'present_max' => null, 'queue_max' => null];
            if ($type === 'entrance_line') {
                $b['in'] += (int) $r->getAttribute('in_c');
                $b['out'] += (int) $r->getAttribute('out_c');
                $b['present_max'] = max($b['present_max'] ?? 0, (int) $r->getAttribute('pm'));
            } elseif ($type === 'queue_area') {
                $qm = (int) $r->getAttribute('qm');
                $b['queue_max'] = max($b['queue_max'] ?? 0, $qm);
                $queueMax = max($queueMax ?? 0, $qm);
                $queueSum += (float) $r->getAttribute('qa_sum');
                $queueN += (int) $r->getAttribute('qa_n');
            }
            $buckets[$key] = $b;
        }
        ksort($buckets);

        $hasEntrance = $areas->contains('entrance_line');
        if ($hasEntrance) {
            $series = [];
            foreach ($buckets as $ts => $b) {
                $series[] = ['bucket' => Iso::format(CarbonImmutable::createFromTimestampUTC($ts)), 'in' => $b['in'], 'out' => $b['out'], 'present_max' => $b['present_max'], 'queue_max' => $b['queue_max']];
            }
        } else {
            // no entrance line: the guests come from the sessions (docs/06 section 5), `out` is unknown
            $series = array_map(fn (array $p) => [
                'bucket' => Iso::format($p['bucket']), 'in' => $p['guests_in'], 'out' => null,
                'present_max' => $p['guests_present_max'], 'queue_max' => $p['queue_max'],
            ], $this->metrics->series($q));
        }

        $queue = null;
        if ($queueN > 0) {
            $avgLen = $queueSum / $queueN;
            $gap = $this->queue->medianGapMinutesBetween($q->venue, $q->fromUtc, $q->toUtc);
            $queue = ['avg_len' => round($avgLen, 2), 'max_len' => $queueMax, 'avg_wait_min' => (int) ceil($avgLen * $gap - 1e-9)];
        }

        return ['in_total' => array_sum(array_column($series, 'in')), 'series' => $series, 'queue' => $queue];
    }

    /**
     * KPI of waiters from waiter_metrics_daily; reaction times are exact (from the notifications).
     *
     * @return array<string, mixed>
     */
    public function waiters(AnalyticsQuery $q, ?int $onlyUserId): array
    {
        $rows = WaiterMetricsDaily::query()
            ->where('venue_id', $q->venue->id)
            ->where('bucket_date', '>=', $q->fromDateString())->where('bucket_date', '<=', $q->toDateString())
            ->when($onlyUserId !== null, fn ($qq) => $qq->where('user_id', $onlyUserId))
            ->get()->groupBy('user_id');
        $names = User::query()->whereIn('id', $rows->keys())->pluck('name', 'id');

        $list = [];
        foreach ($rows as $userId => $days) {
            $reaction = $this->reactionTimes($q, (int) $userId);
            $avg = Stats::mean($reaction);
            $p90 = Stats::percentile($reaction, 0.9);
            $list[] = [
                'user' => ['id' => (int) $userId, 'name' => $names[$userId] ?? null],
                'alerts_received' => (int) $days->sum('alerts_received'),
                'alerts_accepted' => (int) $days->sum('alerts_accepted'),
                'response_avg_sec' => $avg === null ? null : (int) round($avg),
                'response_p90_sec' => $p90 === null ? null : (int) round($p90),
                'sessions_served' => (int) $days->sum('sessions_served'),
                'false_alarms' => (int) $days->sum('false_alarms'),
            ];
        }
        usort($list, fn ($a, $b) => [$b['alerts_accepted'], $a['user']['id']] <=> [$a['alerts_accepted'], $b['user']['id']]);

        return ['waiters' => $list];
    }

    /**
     * First alerts acknowledged with `accepted|on_my_way`: seconds between sending and the answer.
     *
     * @return list<int>
     */
    private function reactionTimes(AnalyticsQuery $q, ?int $userId = null): array
    {
        $query = Notification::query()
            ->where('venue_id', $q->venue->id)
            ->where('repeat_no', 0)
            ->whereIn('ack_action', [AckAction::Accepted->value, AckAction::OnMyWay->value])
            ->whereNotNull('response_seconds')
            ->where('created_at', '>=', $q->fromUtc)->where('created_at', '<', $q->toUtc)
            ->when($userId !== null, fn ($qq) => $qq->where('user_id', $userId));
        if ($q->zoneId !== 0) {
            $query->whereIn('table_id', $this->zoneTableIds($q));
        }

        return $query->pluck('response_seconds')->map(fn ($v) => (int) $v)->values()->all();
    }

    /**
     * Sessions of the venue (and zone) whose `$column` falls into the range.
     *
     * @return Builder<TableSession>
     */
    private function sessions(AnalyticsQuery $q, string $column): Builder
    {
        return TableSession::query()
            ->where('venue_id', $q->venue->id)
            ->where($column, '>=', $q->fromUtc)->where($column, '<', $q->toUtc)
            ->when($q->zoneId !== 0, fn ($qq) => $qq->whereIn('table_id', $this->zoneTableIds($q)));
    }

    /** @return list<int> */
    private function zoneTableIds(AnalyticsQuery $q): array
    {
        return Table::withTrashed()->where('venue_id', $q->venue->id)->where('zone_id', $q->zoneId)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function bucketOf(CarbonImmutable $hour, AnalyticsQuery $q): CarbonImmutable
    {
        $local = $hour->setTimezone($q->timezone);

        return match ($q->granularity) {
            'hour' => $hour,
            'day' => $local->startOfDay()->utc(),
            default => $local->startOfWeek()->startOfDay()->utc(),
        };
    }
}
