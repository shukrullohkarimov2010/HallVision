<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Venues\UpdateOrganizationRequest;
use App\Models\Organization;
use App\Services\Audit;
use App\Support\Iso;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class OrganizationController extends Controller
{
    public function show(): JsonResponse
    {
        Gate::authorize('organization.view');

        return response()->json(['data' => $this->present($this->current())]);
    }

    public function update(UpdateOrganizationRequest $request): JsonResponse
    {
        Gate::authorize('organization.update');
        $organization = $this->current();
        $before = $organization->only(['name', 'settings']);

        $organization->fill($request->validated())->save();

        [$old, $new] = Audit::diff($before, $organization->only(['name', 'settings']));
        if ($new !== []) {
            Audit::log('organization.updated', $organization, $old, $new, $organization->id);
        }

        return response()->json(['data' => $this->present($organization->refresh())]);
    }

    private function current(): Organization
    {
        return Organization::query()->with('plan')->find(Tenant::id()) ?? throw ApiException::notFound();
    }

    /** @return array<string, mixed> */
    private function present(Organization $o): array
    {
        return [
            'id' => $o->id,
            'name' => $o->name,
            'slug' => $o->slug,
            'status' => $o->status->value,
            'plan' => $o->plan ? ['id' => $o->plan->id, 'code' => $o->plan->code, 'name' => $o->plan->name, 'limits' => $o->plan->limits] : null,
            'trial_ends_at' => Iso::format($o->trial_ends_at),
            'settings' => $o->settings,
        ];
    }
}
