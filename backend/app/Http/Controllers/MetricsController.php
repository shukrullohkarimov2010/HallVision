<?php

namespace App\Http\Controllers;

use App\Enums\EdgeDeviceStatus;
use App\Enums\TableStatus;
use App\Models\EdgeDevice;
use App\Models\Notification;
use App\Models\Table;
use App\Models\TableEvent;
use App\Support\Metrics;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Queue;

/**
 * GET /metrics: Prometheus text exposition (docs/01 section 9), Bearer METRICS_TOKEN. Without a configured token the
 * endpoint does not exist (404), so a forgotten variable never exposes it.
 */
class MetricsController extends Controller
{
    public const QUEUES = ['broadcasts', 'notifications', 'observations', 'default'];

    public function __invoke(Request $request): Response
    {
        $token = (string) config('hallvision.metrics_token');
        if ($token === '') {
            abort(404);
        }
        if (! hash_equals($token, (string) $request->bearerToken())) {
            abort(401);
        }

        $lines = Tenant::withoutScope(fn () => $this->collect());

        return response(implode("\n", $lines)."\n", 200, ['Content-Type' => 'text/plain; version=0.0.4; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    /** @return list<string> */
    private function collect(): array
    {
        $out = [];

        $out[] = '# HELP hv_queue_size Jobs waiting in a queue.';
        $out[] = '# TYPE hv_queue_size gauge';
        $ages = [];
        foreach (self::QUEUES as $queue) {
            try {
                $connection = Queue::connection();
                $out[] = sprintf('hv_queue_size{queue="%s"} %d', $queue, $connection->size($queue));
                $created = $connection->creationTimeOfOldestPendingJob($queue);
                $ages[$queue] = $created === null ? 0 : max(0, now()->getTimestamp() - (int) $created);
            } catch (\Throwable) {
                // queue backend unreachable: the series is absent, which alerting treats as "down"
            }
        }
        $out[] = '# HELP hv_queue_oldest_job_age_seconds Age of the oldest waiting job (queue delay).';
        $out[] = '# TYPE hv_queue_oldest_job_age_seconds gauge';
        foreach ($ages as $queue => $age) {
            $out[] = sprintf('hv_queue_oldest_job_age_seconds{queue="%s"} %d', $queue, $age);
        }

        $devices = EdgeDevice::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $out[] = '# HELP hv_edge_devices Edge devices by status.';
        $out[] = '# TYPE hv_edge_devices gauge';
        foreach (EdgeDeviceStatus::cases() as $status) {
            $out[] = sprintf('hv_edge_devices{status="%s"} %d', $status->value, (int) ($devices[$status->value] ?? 0));
        }

        $tables = Table::query()->where('is_active', true)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $out[] = '# HELP hv_tables Active tables by status.';
        $out[] = '# TYPE hv_tables gauge';
        foreach (TableStatus::cases() as $status) {
            $out[] = sprintf('hv_tables{status="%s"} %d', $status->value, (int) ($tables[$status->value] ?? 0));
        }

        $latency = Metrics::observationLatency();
        $out[] = '# HELP hv_observation_latency_seconds From observation occurred_at on the edge to the committed table state.';
        $out[] = '# TYPE hv_observation_latency_seconds histogram';
        foreach (Metrics::LATENCY_BUCKETS as $i => $le) {
            $out[] = sprintf('hv_observation_latency_seconds_bucket{le="%s"} %d', self::number($le), $latency['buckets'][$i]);
        }
        $out[] = sprintf('hv_observation_latency_seconds_bucket{le="+Inf"} %d', $latency['count']);
        $out[] = sprintf('hv_observation_latency_seconds_sum %s', self::number($latency['sum']));
        $out[] = sprintf('hv_observation_latency_seconds_count %d', $latency['count']);

        $hourAgo = now()->subHour();
        $out[] = '# HELP hv_table_events_last_hour Table events received during the last hour.';
        $out[] = '# TYPE hv_table_events_last_hour gauge';
        $out[] = sprintf('hv_table_events_last_hour %d', TableEvent::query()->where('received_at', '>=', $hourAgo)->count());

        $alerts = Notification::query()->where('created_at', '>=', $hourAgo)->whereIn('data->kind', ['alert', 'escalation'])
            ->selectRaw("json_unquote(json_extract(data, '$.kind')) as kind, count(distinct json_unquote(json_extract(data, '$.alert_id'))) as total")
            ->groupBy('kind')->pluck('total', 'kind');
        $out[] = '# HELP hv_alerts_last_hour Distinct alerts raised during the last hour.';
        $out[] = '# TYPE hv_alerts_last_hour gauge';
        foreach (['alert', 'escalation'] as $kind) {
            $out[] = sprintf('hv_alerts_last_hour{kind="%s"} %d', $kind, (int) ($alerts[$kind] ?? 0));
        }

        $out[] = '# HELP hv_notifications_failed_last_hour Notifications that failed to send during the last hour.';
        $out[] = '# TYPE hv_notifications_failed_last_hour gauge';
        $out[] = sprintf('hv_notifications_failed_last_hour %d', Notification::query()->where('created_at', '>=', $hourAgo)->where('status', 'failed')->count());

        return $out;
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(sprintf('%.3F', $value), '0'), '.') ?: '0';
    }
}
