<?php

namespace App\Services\Forecast;

use App\Enums\TableStatus;
use App\Models\Forecast;
use App\Models\MetricsHourly;
use App\Models\Table;
use App\Models\TableSession;
use App\Models\Venue;
use App\Services\Billing\PlanLimits;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Release forecast of the tables and the flow forecast (docs/06 section 6). Calls the ai-service
 * (`POST /forecast/table-release`, `POST /forecast/flow`); when it is not configured, down or answers with garbage, the
 * same heuristics run in PHP (PhpForecaster), so the hall map never depends on the service. The table forecast is
 * cached for 30 s per venue and stored in `forecasts` (at most one row per session per 5 minutes, kept 7 days).
 *
 * @phpstan-import-type ForecastTableIn from PhpForecaster
 * @phpstan-import-type HistoryIn from PhpForecaster
 */
final class ForecastClient
{
    public const CACHE_SECONDS = 30;

    /** History of closed sessions is reread at most this often. */
    public const HISTORY_CACHE_SECONDS = 300;

    public const HISTORY_DAYS = 60;

    public const HISTORY_LIMIT = 20_000;

    /** After a connection failure the service is not tried again for this many seconds. */
    public const DOWN_SECONDS = 60;

    /** A session is written to `forecasts` at most once per this many seconds. */
    public const STORE_EVERY_SECONDS = 300;

    public function __construct(private readonly PhpForecaster $php) {}

    /** Forecast of the venue, `VenueForecast::empty()` when the plan has no `forecast` feature. */
    public function tables(Venue $venue, ?CarbonImmutable $now = null): VenueForecast
    {
        if (! $this->enabled($venue)) {
            return VenueForecast::empty();
        }

        return Cache::remember(self::key($venue->id), self::CACHE_SECONDS, fn () => $this->computeTables($venue, $now ?? CarbonImmutable::now()));
    }

    /**
     * Body of GET /analytics/forecast (docs/03 section 8): occupied and cleaning tables by predicted release.
     *
     * @return array{tables: list<array{table_id: int, number: string, status: string, predicted_free_at: string|null, minutes_left: int|null, method: string}>, next_free: array{table_id: int, predicted_free_at: string}|null, flow_next_hours: list<array{hour: string, expected_occupancy: float|null, expected_guests_in: float|null}>|null}
     */
    public function report(Venue $venue, ?CarbonImmutable $now = null): array
    {
        $forecast = $this->tables($venue, $now);
        $numbers = Tenant::runAs($venue->organization_id, fn () => Table::query()->where('venue_id', $venue->id)->whereIn('id', array_keys($forecast->tables))->pluck('number', 'id'));

        $rows = [];
        foreach ($forecast->tables as $id => $t) {
            if ($t['status'] === 'free' || $t['predicted_free_at'] === null) {
                continue;
            }
            $rows[] = [
                'table_id' => $id, 'number' => (string) ($numbers[$id] ?? ''), 'status' => $t['status'],
                'predicted_free_at' => $t['predicted_free_at'],
                'minutes_left' => $t['remaining_seconds'] === null ? null : (int) ceil($t['remaining_seconds'] / 60),
                'method' => $t['method'],
            ];
        }
        usort($rows, fn (array $a, array $b) => [$a['predicted_free_at'], $a['table_id']] <=> [$b['predicted_free_at'], $b['table_id']]);

        return ['tables' => $rows, 'next_free' => $forecast->nextFree, 'flow_next_hours' => $this->flow($venue, $now)['flow_next_hours']];
    }

    /** Drops the cached forecast (a table changed its state). */
    public function forget(int $venueId): void
    {
        Cache::forget(self::key($venueId));
    }

    /**
     * Expected guests and load for the next hours.
     *
     * @return array{flow_next_hours: list<array{hour: string, expected_occupancy: float|null, expected_guests_in: float|null}>|null, trend_k: float|null, reason: string|null}
     */
    public function flow(Venue $venue, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $tz = $venue->timezone ?: 'UTC';
        $history = Tenant::runAs($venue->organization_id, fn () => MetricsHourly::query()
            ->where('venue_id', $venue->id)->where('zone_id', 0)
            ->where('bucket_start', '>=', $now->subDays(PhpForecaster::FLOW_WINDOW_DAYS + 1))
            ->orderBy('bucket_start')->get(['bucket_start', 'guests_in', 'occupancy_avg'])
            ->map(fn (MetricsHourly $m) => [
                'bucket_start' => $m->bucket_start->toImmutable()->utc(),
                'guests_in' => $m->getAttribute('guests_in') !== null ? (int) $m->getAttribute('guests_in') : null,
                'occupancy' => $m->getAttribute('occupancy_avg') !== null ? (float) $m->getAttribute('occupancy_avg') : null,
            ])->values()->all());

        $remote = $this->remote('/forecast/flow', [
            'now' => $now->utc()->format('Y-m-d\TH:i:s\Z'),
            'timezone' => $tz,
            'history' => array_map(fn (array $b) => [
                'bucket_start' => $b['bucket_start']->format('Y-m-d\TH:i:s\Z'), 'guests_in' => $b['guests_in'], 'occupancy' => $b['occupancy'],
            ], $history),
        ]);
        if ($remote !== null && array_key_exists('flow_next_hours', $remote)) {
            $hours = $remote['flow_next_hours'];
            if ($hours === null || (is_array($hours) && array_is_list($hours))) {
                return ['flow_next_hours' => $hours, 'trend_k' => $remote['trend_k'] ?? null, 'reason' => $remote['reason'] ?? null];
            }
        }

        return $this->php->flow($now, $tz, $history);
    }

    private static function key(int $venueId): string
    {
        return "forecast:table-release:{$venueId}";
    }

    private function enabled(Venue $venue): bool
    {
        $organization = $venue->organization;

        return $organization !== null && PlanLimits::hasFeature($organization, 'forecast');
    }

    private function computeTables(Venue $venue, CarbonImmutable $now): VenueForecast
    {
        return Tenant::runAs($venue->organization_id, function () use ($venue, $now): VenueForecast {
            $tz = $venue->timezone ?: 'UTC';
            $tables = Table::query()->where('venue_id', $venue->id)->where('is_active', true)->with('currentSession')->orderBy('id')->get();

            $input = [];
            $sessions = [];
            foreach ($tables as $table) {
                $row = ['table_id' => $table->id, 'status' => $table->status->value];
                $current = $table->getRelation('currentSession');
                $session = $current instanceof TableSession ? $current : null;
                if (in_array($table->status, [TableStatus::Seated, TableStatus::Waiting, TableStatus::Serving], true)) {
                    $seated = ($session->seated_at ?? $table->status_since ?? $now)->toImmutable()->utc();
                    $local = $seated->setTimezone($tz);
                    $row += [
                        'seated_at' => $seated, 'guests' => (int) ($session->guests_peak ?? 0),
                        'first_service_at' => $session?->first_service_at?->toImmutable()->utc(),
                        'hour_of_day' => (int) $local->format('G'), 'dow' => $local->dayOfWeekIso,
                    ];
                } elseif ($table->status === TableStatus::Cleaning) {
                    $row['cleaning_started_at'] = ($session->cleaning_started_at ?? $table->status_since ?? $now)->toImmutable()->utc();
                }
                $input[] = $row;
                if ($session !== null) {
                    $sessions[$table->id] = $session->id;
                }
            }

            $history = $this->history($venue, $now);
            $result = $this->askService($now, $input, $history);
            $source = 'ai-service';
            if ($result === null) {
                $result = $this->php->tableRelease($now, $input, $history);
                $source = 'php';
            }

            $byTable = [];
            foreach ($result['tables'] as $row) {
                $byTable[$row['table_id']] = $row;
            }
            $this->store($venue, $byTable, $sessions, $now);

            return new VenueForecast($byTable, $result['next_free'], $source);
        });
    }

    /**
     * @param  list<array<string, mixed>>  $tables
     * @param  list<HistoryIn>  $history
     * @return array{tables: list<array{table_id: int, status: string, remaining_seconds: int|null, predicted_free_at: string|null, method: string, soon_free: bool, cohort_size: int}>, next_free: array{table_id: int, predicted_free_at: string}|null}|null
     */
    private function askService(CarbonImmutable $now, array $tables, array $history): ?array
    {
        $iso = fn (?CarbonImmutable $t): ?string => $t?->utc()->format('Y-m-d\TH:i:s\Z');
        $payload = [
            'now' => $iso($now),
            'tables' => array_map(fn (array $t) => array_filter([
                'table_id' => $t['table_id'], 'status' => $t['status'],
                'seated_at' => $iso($t['seated_at'] ?? null), 'guests' => $t['guests'] ?? null,
                'first_service_at' => $iso($t['first_service_at'] ?? null), 'cleaning_started_at' => $iso($t['cleaning_started_at'] ?? null),
                'hour_of_day' => $t['hour_of_day'] ?? null, 'dow' => $t['dow'] ?? null,
            ], fn ($v) => $v !== null), $tables),
            'history' => $history,
        ];

        $response = $this->remote('/forecast/table-release', $payload);
        if ($response === null || ! isset($response['tables']) || ! is_array($response['tables']) || count($response['tables']) !== count($tables)) {
            return null;
        }

        $rows = [];
        foreach ($response['tables'] as $row) {
            if (! is_array($row) || ! isset($row['table_id'], $row['status'], $row['method']) || ! array_key_exists('remaining_seconds', $row) || ! array_key_exists('predicted_free_at', $row)) {
                return null;
            }
            $rows[] = [
                'table_id' => (int) $row['table_id'], 'status' => (string) $row['status'],
                'remaining_seconds' => $row['remaining_seconds'] === null ? null : (int) $row['remaining_seconds'],
                'predicted_free_at' => $row['predicted_free_at'] === null ? null : (string) $row['predicted_free_at'],
                'method' => (string) $row['method'], 'soon_free' => (bool) ($row['soon_free'] ?? false), 'cohort_size' => (int) ($row['cohort_size'] ?? 0),
            ];
        }
        $next = $response['next_free'] ?? null;

        return [
            'tables' => $rows,
            'next_free' => is_array($next) && isset($next['table_id'], $next['predicted_free_at']) ? ['table_id' => (int) $next['table_id'], 'predicted_free_at' => (string) $next['predicted_free_at']] : null,
        ];
    }

    /**
     * Closed sessions of the last 60 days with valid durations (venue-local hour and weekday of the seating).
     *
     * @return list<HistoryIn>
     */
    private function history(Venue $venue, CarbonImmutable $now): array
    {
        return Cache::remember("forecast:history:{$venue->id}", self::HISTORY_CACHE_SECONDS, function () use ($venue, $now): array {
            $tz = $venue->timezone ?: 'UTC';

            return TableSession::query()
                ->where('venue_id', $venue->id)
                ->whereNotNull('closed_at')->whereNotNull('service_seconds')
                ->whereBetween('service_seconds', [0, 86400])
                ->where('seated_at', '>=', $now->subDays(self::HISTORY_DAYS))
                ->orderByDesc('seated_at')->limit(self::HISTORY_LIMIT)
                ->get(['seated_at', 'service_seconds', 'guests_peak', 'cleaning_seconds', 'flags'])
                ->reject(fn (TableSession $s) => (bool) (((array) $s->flags)['stale'] ?? false))
                ->map(function (TableSession $s) use ($tz): array {
                    $local = $s->seated_at->toImmutable()->setTimezone($tz);
                    $cleaning = $s->cleaning_seconds;

                    return [
                        'service_seconds' => (int) $s->service_seconds, 'guests_peak' => (int) $s->guests_peak,
                        'seated_hour' => (int) $local->format('G'), 'dow' => $local->dayOfWeekIso,
                        'cleaning_seconds' => $cleaning !== null && $cleaning >= 0 && $cleaning <= 86400 ? (int) $cleaning : null,
                    ];
                })->values()->all();
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $byTable
     * @param  array<int, int>  $sessions  table id => current session id
     */
    private function store(Venue $venue, array $byTable, array $sessions, CarbonImmutable $now): void
    {
        $recent = Forecast::query()->where('venue_id', $venue->id)
            ->where('created_at', '>=', $now->subSeconds(self::STORE_EVERY_SECONDS))->pluck('session_id')->flip();

        $rows = [];
        foreach ($byTable as $tableId => $row) {
            $sessionId = $sessions[$tableId] ?? null;
            if ($sessionId === null || $row['predicted_free_at'] === null || $row['status'] === 'free' || $recent->has($sessionId)) {
                continue;
            }
            $rows[] = [
                'organization_id' => $venue->organization_id, 'venue_id' => $venue->id, 'table_id' => $tableId, 'session_id' => $sessionId,
                'predicted_free_at' => CarbonImmutable::parse($row['predicted_free_at'])->utc()->format('Y-m-d H:i:s'),
                'method' => $row['method'], 'created_at' => $now->utc()->format('Y-m-d H:i:s'),
            ];
        }
        if ($rows !== []) {
            Forecast::query()->insert($rows);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null null: not configured, down, or not a valid answer
     */
    private function remote(string $path, array $payload): ?array
    {
        $url = trim((string) config('services.ai_service.url'));
        if ($url === '' || Cache::get('forecast:ai-service-down')) {
            return null;
        }

        try {
            $response = Http::withHeaders(['X-Internal-Key' => (string) config('services.ai_service.key')])
                ->acceptJson()
                ->connectTimeout(1)->timeout((int) config('services.ai_service.timeout', 3))
                ->post(rtrim($url, '/').$path, $payload);
        } catch (Throwable) {
            Cache::put('forecast:ai-service-down', true, self::DOWN_SECONDS);

            return null;
        }

        if ($response->serverError()) {
            Cache::put('forecast:ai-service-down', true, self::DOWN_SECONDS);

            return null;
        }
        $json = $response->successful() ? $response->json() : null;

        return is_array($json) ? $json : null;
    }
}
