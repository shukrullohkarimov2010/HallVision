<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\AiReportResource;
use App\Models\AiReport;
use App\Models\Venue;
use App\Services\Billing\PlanLimits;
use App\Services\Reports\AiReportGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * AI reports (docs/03 section 8, docs/06 section 7). Order of checks: venue / report in the organization (404) -> role
 * `ai_reports.view` (owner, manager) -> plan feature `ai_reports` (402) -> input (422). 5 manual generations per
 * organization in 24 hours.
 */
class AiReportController extends Controller
{
    public function __construct(private readonly AiReportGenerator $generator) {}

    /** GET /ai-reports?venue_id=&period_type=daily|weekly */
    public function index(Request $request): JsonResponse
    {
        $venue = $this->venue($request);
        Gate::authorize('ai_reports.view', $venue);
        $this->ensureFeature($venue);
        $data = $request->validate(['period_type' => ['sometimes', 'in:daily,weekly']]);

        $query = AiReport::query()->where('venue_id', $venue->id)
            ->when(isset($data['period_type']), fn ($q) => $q->where('period_type', $data['period_type']))
            ->orderByDesc('period_start')->orderByDesc('id');

        return $this->paginated($query->paginate($this->perPage($request)), fn (AiReport $r) => (new AiReportResource($r))->resolve());
    }

    /** GET /ai-reports/{id} */
    public function show(AiReport $aiReport): AiReportResource
    {
        Gate::authorize('ai_reports.view', $aiReport);
        $this->ensureFeature($aiReport->venue ?? throw ApiException::notFound());

        return new AiReportResource($aiReport);
    }

    /**
     * POST /ai-reports/generate {venue_id, period_type, period_start}: 201 for a new report, 200 when the report of
     * that period is replaced. `period_start` is a venue-local date; a weekly report covers its Monday-Sunday week.
     */
    public function generate(Request $request): JsonResponse
    {
        $venue = $this->venue($request);
        Gate::authorize('ai_reports.view', $venue);
        $this->ensureFeature($venue);
        $data = $request->validate([
            'period_type' => ['required', 'in:daily,weekly'],
            'period_start' => ['required', 'date_format:Y-m-d'],
        ]);

        [$start, $end] = AiReportGenerator::period($venue, $data['period_type'], $data['period_start']);
        $today = CarbonImmutable::now($venue->timezone ?: 'UTC')->startOfDay();
        if ($start->gt($today)) {
            throw ValidationException::withMessages(['period_start' => [__('errors.ai_report_future_period')]]);
        }
        $historyDays = PlanLimits::historyDays($venue->organization ?? throw ApiException::notFound());
        if ($start->lt($today->subDays($historyDays))) {
            throw ApiException::planLimitReached(['limit' => $historyDays, 'current' => (int) $start->diffInDays($today), 'feature' => 'history_days']);
        }

        if ($this->generator->manualCount($venue->organization_id) >= AiReportGenerator::MANUAL_LIMIT_PER_DAY) {
            throw ApiException::rateLimited(
                $this->generator->secondsUntilFree($venue->organization_id),
                __('errors.ai_report_limit', ['max' => AiReportGenerator::MANUAL_LIMIT_PER_DAY]),
                ['limit' => AiReportGenerator::MANUAL_LIMIT_PER_DAY],
            );
        }

        $report = $this->generator->generate($venue, $data['period_type'], $start, $end, manual: true);

        return (new AiReportResource($report))->response()->setStatusCode($report->wasRecentlyCreated ? 201 : 200);
    }

    private function ensureFeature(Venue $venue): void
    {
        if (! PlanLimits::hasFeature($venue->organization ?? throw ApiException::notFound(), 'ai_reports')) {
            throw ApiException::planLimitReached(['feature' => 'ai_reports']);
        }
    }

    /** The venue of `venue_id` (required) inside the organization, else 404. */
    private function venue(Request $request): Venue
    {
        $request->validate(['venue_id' => ['required', 'integer', 'min:1']]);

        return Venue::query()->find((int) $request->input('venue_id')) ?? throw ApiException::notFound();
    }
}
