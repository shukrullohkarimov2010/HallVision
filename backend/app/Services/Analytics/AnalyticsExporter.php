<?php

namespace App\Services\Analytics;

use App\Models\Table;
use App\Models\TableEvent;
use App\Models\TableSession;
use App\Support\Iso;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Rows of `GET /analytics/export` (docs/03 section 8): header + a lazy row source per export type. Synchronous exports
 * are limited to 100 000 rows; a bigger period is refused with 422 (the async variant of the spec is not in the MVP).
 */
final class AnalyticsExporter
{
    public const TYPES = ['occupancy', 'waiting', 'turnover', 'events', 'sessions'];

    public const MAX_ROWS = 100_000;

    public function __construct(private readonly MetricsReader $metrics) {}

    /**
     * @return array{0: list<string>, 1: Closure(): iterable<list<scalar|null>>}
     */
    public function build(string $type, AnalyticsQuery $q): array
    {
        return match ($type) {
            'occupancy' => $this->fromSeries($q, ['bucket', 'occupancy', 'occupied_tables', 'guests_present_max', 'sessions_started', 'guests_in'],
                fn (array $p) => [Iso::format($p['bucket']), $p['occupancy_avg'], $p['occupied_tables_avg'], $p['guests_present_max'], $p['sessions_started'], $p['guests_in']]),
            'waiting' => $this->fromSeries($q, ['bucket', 'sessions', 'wait_avg_sec', 'wait_p90_sec', 'wait_exceeded_count'],
                fn (array $p) => [Iso::format($p['bucket']), $p['sessions_started'], $p['wait_avg_sec'], $p['wait_p90_sec'], $p['wait_exceeded_count']]),
            'turnover' => $this->fromSeries($q, ['bucket', 'sessions_closed', 'cleaning_avg_sec', 'idle_avg_sec'],
                fn (array $p) => [Iso::format($p['bucket']), $p['sessions_closed'], $p['cleaning_avg_sec'], $p['turnover_avg_sec']]),
            'events' => $this->events($q),
            default => $this->sessions($q),
        };
    }

    /**
     * @param  list<string>  $headings
     * @return array{0: list<string>, 1: Closure(): iterable<list<scalar|null>>}
     */
    private function fromSeries(AnalyticsQuery $q, array $headings, Closure $map): array
    {
        $series = $this->metrics->series($q);

        return [$headings, fn () => array_map($map, $series)];
    }

    /** @return array{0: list<string>, 1: Closure(): iterable<list<scalar|null>>} */
    private function events(AnalyticsQuery $q): array
    {
        $query = TableEvent::query()->where('venue_id', $q->venue->id)
            ->where('occurred_at', '>=', $q->fromUtc)->where('occurred_at', '<', $q->toUtc)
            ->when($q->zoneId !== 0, fn (Builder $b) => $b->whereIn('table_id', $this->zoneTableIds($q)));
        $this->guardSize($query);
        $numbers = $this->tableNumbers($q);

        return [
            ['id', 'occurred_at', 'type', 'table', 'session_id', 'from_status', 'to_status', 'source', 'confidence'],
            fn () => $query->clone()->orderBy('occurred_at')->orderBy('id')->lazy(1000)->map(fn (TableEvent $e) => [
                $e->id, Iso::millis($e->occurred_at), $e->type->value, $numbers[$e->table_id] ?? null, $e->session_id,
                $e->from_status, $e->to_status, $e->source->value, $e->confidence,
            ]),
        ];
    }

    /** @return array{0: list<string>, 1: Closure(): iterable<list<scalar|null>>} */
    private function sessions(AnalyticsQuery $q): array
    {
        $query = TableSession::query()->where('venue_id', $q->venue->id)
            ->where('seated_at', '>=', $q->fromUtc)->where('seated_at', '<', $q->toUtc)
            ->when($q->zoneId !== 0, fn (Builder $b) => $b->whereIn('table_id', $this->zoneTableIds($q)));
        $this->guardSize($query);
        $numbers = $this->tableNumbers($q);

        return [
            ['id', 'table', 'seated_at', 'first_service_at', 'left_at', 'cleaned_at', 'closed_at', 'guests_peak', 'wait_seconds', 'service_seconds', 'cleaning_seconds', 'turnover_seconds', 'wait_exceeded'],
            fn () => $query->clone()->orderBy('seated_at')->orderBy('id')->lazy(1000)->map(fn (TableSession $s) => [
                $s->id, $numbers[$s->table_id] ?? null, Iso::format($s->seated_at), Iso::format($s->first_service_at), Iso::format($s->left_at),
                Iso::format($s->cleaned_at), Iso::format($s->closed_at), $s->guests_peak, $s->wait_seconds, $s->service_seconds,
                $s->cleaning_seconds, $s->turnover_seconds, (int) (bool) (((array) $s->flags)['wait_exceeded'] ?? false),
            ]),
        ];
    }

    /** @param  Builder<covariant Model>  $query */
    private function guardSize(Builder $query): void
    {
        if ($query->count() > self::MAX_ROWS) {
            throw ValidationException::withMessages(['to' => [__('errors.analytics_too_many_rows', ['max' => self::MAX_ROWS])]]);
        }
    }

    /** @return array<int, string> */
    private function tableNumbers(AnalyticsQuery $q): array
    {
        return Table::withTrashed()->where('venue_id', $q->venue->id)->pluck('number', 'id')->all();
    }

    /** @return list<int> */
    private function zoneTableIds(AnalyticsQuery $q): array
    {
        return Table::withTrashed()->where('venue_id', $q->venue->id)->where('zone_id', $q->zoneId)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
