<?php

namespace App\Http\Middleware;

use App\Enums\OrganizationStatus;
use App\Exceptions\ApiException;
use App\Models\Organization;
use App\Services\Billing\PlanLimits;
use App\Support\Iso;
use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `org.active` - subscription gate for tenant endpoints (docs/06 section 8).
 * trial / active: everything. suspended (or an expired trial): reads for 7 days, no writes. cancelled: nothing.
 * `GET /organization` always works so the client can show the reason. Super admins are never blocked.
 */
class EnsureOrganizationActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $organization = Organization::query()->find(Tenant::id());
        if (! $organization || $request->user()?->is_super_admin) {
            return $next($request);
        }

        if (PlanLimits::isOperational($organization) || ($request->isMethod('GET') && $request->is('api/v1/organization'))) {
            return $next($request);
        }

        $until = PlanLimits::readOnlyUntil($organization);
        $readAllowed = $organization->status !== OrganizationStatus::Cancelled && $until !== null && $until->isFuture();

        if ($readAllowed && $request->isMethod('GET')) {
            return $next($request);
        }

        throw ApiException::planLimitReached([
            'reason' => 'subscription',
            'status' => $organization->status->value,
            'read_only_until' => Iso::format($until),
        ]);
    }
}
