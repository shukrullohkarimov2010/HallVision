<?php

namespace App\Services\Reports;

use App\Models\AiReport;
use App\Models\AuditLog;
use App\Models\Venue;
use App\Services\Audit;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Builds and stores AI reports (docs/06 section 7). The text comes from the ai-service `POST /reports/generate`
 * (an LLM when `LLM_API_KEY` is set there, otherwise its template); when the service is not configured, down, or answers
 * with garbage, the PHP twin of the template (`ReportTemplate`) is used, so the feature never depends on it.
 * A report is unique per (venue, period type, period start, language): generating again replaces it.
 *
 * @phpstan-import-type Structured from ReportTemplate
 */
final class AiReportGenerator
{
    /** Manual generations per organization in any 24 hours (docs/03 section 8). */
    public const MANUAL_LIMIT_PER_DAY = 5;

    public const AUDIT_ACTION = 'ai_report.generated';

    public function __construct(private readonly ReportDataBuilder $data, private readonly ReportTemplate $template) {}

    /**
     * The period of a `period_start`: a day, or the Monday-Sunday week that contains it (venue-local dates).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable} first and last local date at local midnight
     */
    public static function period(Venue $venue, string $periodType, string $date): array
    {
        $start = CarbonImmutable::parse($date, $venue->timezone ?: 'UTC')->startOfDay();
        if ($periodType === 'weekly') {
            $start = $start->startOfWeek();

            return [$start, $start->addDays(6)];
        }

        return [$start, $start];
    }

    /** Creates or replaces the report of the period; `$manual` generations are written to the audit log (the 5/day limit). */
    public function generate(Venue $venue, string $periodType, CarbonImmutable $start, CarbonImmutable $end, bool $manual): AiReport
    {
        $language = in_array($venue->locale, ['ru', 'tg', 'en'], true) ? $venue->locale : 'ru';
        $payload = $this->data->build($venue, $periodType, $start, $end, $language);
        $result = $this->remote($payload) ?? $this->local($payload);

        return Tenant::runAs($venue->organization_id, function () use ($venue, $periodType, $start, $end, $language, $result, $manual): AiReport {
            $report = AiReport::query()->updateOrCreate(
                ['venue_id' => $venue->id, 'period_type' => $periodType, 'period_start' => $start->toDateString(), 'language' => $language],
                [
                    'organization_id' => $venue->organization_id, 'period_end' => $end->toDateString(),
                    'text' => $result['text'], 'structured' => $result['structured'], 'model' => $result['model'],
                    'tokens_in' => $result['tokens_in'], 'tokens_out' => $result['tokens_out'], 'created_at' => now(),
                ],
            );
            Audit::log(self::AUDIT_ACTION, $report, null, ['manual' => $manual, 'source' => $result['source'], 'period_type' => $periodType, 'period_start' => $start->toDateString()], $venue->organization_id);

            return $report;
        });
    }

    /** Manual generations of the organization in the last 24 hours. */
    public function manualCount(int $organizationId, ?CarbonImmutable $now = null): int
    {
        return count($this->manualTimes($organizationId, $now ?? CarbonImmutable::now()));
    }

    /** Seconds until the oldest manual generation of the window leaves it (Retry-After of the 429). */
    public function secondsUntilFree(int $organizationId, ?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $times = $this->manualTimes($organizationId, $now);
        if ($times === []) {
            return 0;
        }

        return max(1, (int) min($times)->addDay()->diffInSeconds($now, true));
    }

    /** @return list<CarbonImmutable> moments of the manual generations inside the last 24 hours */
    private function manualTimes(int $organizationId, CarbonImmutable $now): array
    {
        return Tenant::runAs($organizationId, fn () => AuditLog::query()
            ->where('organization_id', $organizationId)->where('action', self::AUDIT_ACTION)
            ->where('after->manual', true)
            ->where('created_at', '>', $now->subDay())
            ->pluck('created_at')->map(fn ($t) => CarbonImmutable::parse($t))->values()->all());
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{text: string, structured: Structured, model: string|null, tokens_in: int|null, tokens_out: int|null, source: string}|null
     */
    private function remote(array $payload): ?array
    {
        $url = trim((string) config('services.ai_service.url'));
        if ($url === '') {
            return null;
        }

        try {
            $response = Http::withHeaders(['X-Internal-Key' => (string) config('services.ai_service.key')])
                ->acceptJson()->connectTimeout(2)->timeout((int) config('services.ai_service.report_timeout', 40))
                ->post(rtrim($url, '/').'/reports/generate', $payload);
        } catch (Throwable) {
            return null;
        }
        $json = $response->successful() ? $response->json() : null;
        if (! is_array($json) || ! is_string($json['text'] ?? null) || trim($json['text']) === '' || ! is_array($json['structured'] ?? null)) {
            return null;
        }

        $list = fn (mixed $v): array => is_array($v) ? array_values(array_map('strval', array_filter($v, 'is_scalar'))) : [];
        $int = fn (mixed $v): ?int => is_numeric($v) ? (int) $v : null;

        return [
            'text' => ReportTemplate::clip($json['text']),
            'structured' => [
                'highlights' => $list($json['structured']['highlights'] ?? null),
                'problems' => $list($json['structured']['problems'] ?? null),
                'recommendations' => $list($json['structured']['recommendations'] ?? null),
            ],
            'model' => is_string($json['model'] ?? null) ? mb_substr($json['model'], 0, 80) : null,
            'tokens_in' => $int($json['tokens_in'] ?? null),
            'tokens_out' => $int($json['tokens_out'] ?? null),
            'source' => ($json['source'] ?? 'llm') === 'template' ? 'template' : 'llm',
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{text: string, structured: Structured, model: null, tokens_in: null, tokens_out: null, source: string}
     */
    private function local(array $payload): array
    {
        return $this->template->render($payload) + ['model' => null, 'tokens_in' => null, 'tokens_out' => null, 'source' => 'template'];
    }
}
