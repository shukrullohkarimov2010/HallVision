<?php

namespace App\Http\Middleware;

use App\Enums\EdgeDeviceStatus;
use App\Exceptions\ApiException;
use App\Models\EdgeDevice;
use App\Models\Organization;
use App\Services\Billing\PlanLimits;
use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs after `auth:edge`: scopes the request to the device's organization and refuses disabled devices and
 * organizations without an active subscription with 403 device_not_activated (docs/03 section 1, docs/06 section 8).
 */
class EnsureEdgeDevice
{
    public function handle(Request $request, Closure $next): Response
    {
        $device = $request->user('edge');
        if (! $device instanceof EdgeDevice) {
            throw ApiException::deviceNotActivated('unknown');
        }

        if ($device->status === EdgeDeviceStatus::Disabled) {
            throw ApiException::deviceNotActivated('disabled');
        }

        $organization = Tenant::withoutScope(fn () => Organization::query()->find($device->organization_id));
        if (! $organization || ! PlanLimits::isOperational($organization)) {
            throw ApiException::deviceNotActivated('subscription');
        }

        Tenant::set($device->organization_id);
        $request->attributes->set('organization_id', $device->organization_id);

        return $next($request);
    }
}
