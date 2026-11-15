<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\Organization;
use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the current organization from X-Organization-Id (membership is verified) or, when the user has
 * exactly one organization, from the membership. Foreign / unknown organizations answer 404 (docs/03 section 1).
 */
class EnsureOrganization
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            throw ApiException::forbidden();
        }

        $header = $request->header('X-Organization-Id');
        $memberOrgIds = $user->memberships()->pluck('organization_id')->unique()->values();

        if ($header !== null && $header !== '') {
            if (! ctype_digit((string) $header)) {
                throw ApiException::notFound();
            }
            $orgId = (int) $header;

            if (! $user->is_super_admin && ! $memberOrgIds->contains($orgId)) {
                throw ApiException::notFound();
            }
            if (! Organization::query()->whereKey($orgId)->exists()) {
                throw ApiException::notFound();
            }
        } elseif ($memberOrgIds->count() === 1) {
            $orgId = (int) $memberOrgIds->first();
        } elseif ($user->is_super_admin) {
            $orgId = null; // super admins work cross-tenant on /admin endpoints
        } else {
            throw ApiException::validation(__('errors.organization_required'), ['X-Organization-Id' => [__('errors.organization_required')]]);
        }

        Tenant::set($orgId);
        $request->attributes->set('organization_id', $orgId);

        return $next($request);
    }
}
