<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Venue;
use App\Services\Analytics\AnalyticsQuery;
use App\Services\Analytics\AnalyticsReports;
use App\Services\Analytics\MetricsReader;
use App\Services\Billing\PlanLimits;
use App\Services\Forecast\ForecastClient;
use App\Support\PermissionMatrix;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Analytics, read side (docs/03 section 8). Roles: owner/manager everything, host only occupancy (`analytics.light`),
 * waiter only own KPI (`analytics.personal`). The history depth of the plan is enforced in AnalyticsQuery.
 */
class AnalyticsController extends Controller
{
    public function __construct(private readonly AnalyticsReports $reports, private readonly MetricsReader $metrics) {}

    /** GET /analytics/occupancy */
    public function occupancy(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->reports->occupancy(AnalyticsQuery::fromRequest($request, 'analytics.light'))]);
    }

    /** GET /analytics/hourly-profile: mean load by weekday and hour; the default range is 28 days. */
    public function hourlyProfile(Request $request): JsonResponse
    {
        $q = AnalyticsQuery::fromRequest($request, 'analytics.light', 28);

        return response()->json(['data' => ['matrix' => $this->metrics->hourlyProfile($q)]]);
    }

    /** GET /analytics/waiting */
    public function waiting(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->reports->waiting(AnalyticsQuery::fromRequest($request, 'analytics.view'))]);
    }

    /** GET /analytics/turnover */
    public function turnover(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->reports->turnover(AnalyticsQuery::fromRequest($request, 'analytics.view'))]);
    }

    /** GET /analytics/flow */
    public function flow(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->reports->flow(AnalyticsQuery::fromRequest($request, 'analytics.view'))]);
    }

    /** GET /analytics/waiters (feature `waiter_kpi`): all waiters for owner/manager, only oneself for a waiter. */
    public function waiters(Request $request): JsonResponse
    {
        $q = AnalyticsQuery::fromRequest($request, 'analytics.personal');
        // The feature is checked here, not by `plan.feature` middleware: a foreign venue must answer 404 first.
        if (! PlanLimits::hasFeature($q->venue->organization, 'waiter_kpi')) {
            throw ApiException::planLimitReached(['feature' => 'waiter_kpi']);
        }
        $user = $request->user();
        $own = $user instanceof User && PermissionMatrix::isWaiterOnly($user, $q->venue->id) ? $user->id : null;

        return response()->json(['data' => $this->reports->waiters($q, $own)]);
    }

    /**
     * GET /analytics/forecast (feature `forecast`, `analytics.light`: the host sees it too): release forecast of the
     * occupied and cleaning tables, the next table to free up and the expected flow of the next hours.
     */
    public function forecast(Request $request, ForecastClient $forecast): JsonResponse
    {
        $request->validate(['venue_id' => ['required', 'integer', 'min:1']]);
        $venue = Venue::query()->find((int) $request->input('venue_id')) ?? throw ApiException::notFound();
        Gate::authorize('analytics.light', $venue);
        if (! PlanLimits::hasFeature($venue->organization ?? throw ApiException::notFound(), 'forecast')) {
            throw ApiException::planLimitReached(['feature' => 'forecast']);
        }

        return response()->json(['data' => $forecast->report($venue)]);
    }

    /** GET /analytics/heatmap: V2, not implemented in the MVP. */
    public function heatmap(Request $request): JsonResponse
    {
        AnalyticsQuery::fromRequest($request, 'analytics.view');

        throw ApiException::notImplemented();
    }
}
