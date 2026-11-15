<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\Organization;
use App\Services\Billing\PlanLimits;
use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** `plan.feature:<feature>` - features closed by the plan answer 402 plan_limit_reached (docs/06 section 8). */
class EnsurePlanFeature
{
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        $organization = Organization::query()->find(Tenant::id()) ?? throw ApiException::notFound();

        if (! PlanLimits::hasFeature($organization, $feature)) {
            throw ApiException::planLimitReached(['feature' => $feature]);
        }

        return $next($request);
    }
}
