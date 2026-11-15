<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\CommandType;
use App\Enums\EdgeDeviceStatus;
use App\Enums\OrganizationStatus;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\EdgeDeviceResource;
use App\Models\Camera;
use App\Models\EdgeDevice;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\TableEvent;
use App\Models\User;
use App\Models\Venue;
use App\Services\Audit;
use App\Services\Edge\CommandQueue;
use App\Support\Iso;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\Rule;

/**
 * Super-admin API (docs/03 section 9), cross-tenant by design: every query runs without the tenant scope.
 * Access: `can:admin` (only `is_super_admin`).
 */
class AdminController extends Controller
{
    public const IMPERSONATION_MINUTES = 30;

    /** GET /admin/organizations?status=&q= */
    public function organizations(Request $request): JsonResponse
    {
        $f = $request->validate(['status' => ['sometimes', Rule::enum(OrganizationStatus::class)], 'q' => ['sometimes', 'string', 'max:160']]);

        return Tenant::withoutScope(function () use ($request, $f): JsonResponse {
            $query = Organization::query()->with('plan:id,code')
                ->withCount(['venues', 'memberships'])
                ->when(isset($f['status']), fn ($q) => $q->where('status', $f['status']))
                ->when(isset($f['q']), fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', '%'.$f['q'].'%')->orWhere('slug', 'like', '%'.$f['q'].'%')))
                ->orderBy('id');

            return $this->paginated($query->paginate($this->perPage($request)), fn (Organization $o) => $this->describeOrganization($o));
        });
    }

    /** PATCH /admin/organizations/{id} {status?, plan_id?, trial_ends_at?} - manual billing (docs/06 section 8). */
    public function updateOrganization(Request $request, int $organization): JsonResponse
    {
        return Tenant::withoutScope(function () use ($request, $organization): JsonResponse {
            $org = Organization::query()->findOrFail($organization);
            $data = $request->validate([
                'status' => ['sometimes', Rule::enum(OrganizationStatus::class)],
                'plan_id' => ['sometimes', 'nullable', 'integer', Rule::exists(Plan::class, 'id')],
                'trial_ends_at' => ['sometimes', 'nullable', 'date'],
            ]);

            $before = ['status' => $org->status->value, 'plan_id' => $org->plan_id, 'trial_ends_at' => Iso::format($org->trial_ends_at)];
            $org->fill($data)->save();
            $after = ['status' => $org->status->value, 'plan_id' => $org->plan_id, 'trial_ends_at' => Iso::format($org->trial_ends_at)];
            [$old, $new] = Audit::diff($before, $after);
            if ($new !== []) {
                Audit::log('admin.organization_updated', $org, $old, $new, $org->id);
            }

            return response()->json(['data' => $this->describeOrganization($org->refresh()->load('plan:id,code')->loadCount(['venues', 'memberships']))]);
        });
    }

    /** GET /admin/edge-devices?status= */
    public function devices(Request $request): JsonResponse
    {
        $f = $request->validate(['status' => ['sometimes', Rule::enum(EdgeDeviceStatus::class)]]);

        return Tenant::withoutScope(function () use ($request, $f): JsonResponse {
            $query = EdgeDevice::query()->withCount('cameras')
                ->when(isset($f['status']), fn ($q) => $q->where('status', $f['status']))
                ->orderBy('id');

            return $this->paginated($query->paginate($this->perPage($request)), fn (EdgeDevice $d) => (new EdgeDeviceResource($d))->resolve() + [
                'organization_id' => $d->organization_id,
            ]);
        });
    }

    /** GET /admin/edge-devices/{id}/metrics */
    public function deviceMetrics(int $device): JsonResponse
    {
        return Tenant::withoutScope(function () use ($device): JsonResponse {
            $d = EdgeDevice::query()->findOrFail($device);

            return response()->json(['data' => [
                'id' => $d->id,
                'organization_id' => $d->organization_id,
                'venue_id' => $d->venue_id,
                'status' => $d->status->value,
                'last_heartbeat_at' => Iso::format($d->last_heartbeat_at),
                'agent_version' => $d->agent_version,
                'model_version' => $d->model_version,
                'config_version' => $d->config_version,
                'clock_skew_ms' => $d->last_seen_clock_skew_ms,
                'ip' => $d->ip,
                'metrics' => (object) ($d->metrics ?? []),
                'cameras' => Camera::query()->where('edge_device_id', $d->id)->orderBy('id')->get()
                    ->map(fn (Camera $c) => ['id' => $c->id, 'name' => $c->name, 'status' => $c->status->value, 'last_frame_at' => Iso::format($c->last_frame_at)])->values(),
            ]]);
        });
    }

    /** POST /admin/edge-devices/{id}/commands {type, payload?} */
    public function deviceCommand(Request $request, int $device, CommandQueue $commands): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::enum(CommandType::class)],
            'payload' => ['sometimes', 'array'],
        ]);

        return Tenant::withoutScope(function () use ($request, $device, $data, $commands): JsonResponse {
            $d = EdgeDevice::query()->findOrFail($device);
            $cmd = $commands->enqueue($d, CommandType::from($data['type']), $data['payload'] ?? [], $request->user()->id);
            Audit::log('admin.device_command', $d, null, ['type' => $data['type']], $d->organization_id);

            return response()->json(['data' => ['command_id' => $cmd->id, 'type' => $cmd->type->value, 'status' => $cmd->status]], 202);
        });
    }

    /** GET /admin/stats - organizations, devices online, cameras, events per day, queue sizes. */
    public function stats(): JsonResponse
    {
        return Tenant::withoutScope(function (): JsonResponse {
            $orgs = Organization::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
            $devices = EdgeDevice::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
            $queues = [];
            foreach (['broadcasts', 'notifications', 'observations', 'default'] as $name) {
                try {
                    $queues[$name] = Queue::size($name);
                } catch (\Throwable) {
                    $queues[$name] = null;
                }
            }

            return response()->json(['data' => [
                'organizations' => ['total' => (int) $orgs->sum()] + collect(OrganizationStatus::cases())->mapWithKeys(fn ($s) => [$s->value => (int) ($orgs[$s->value] ?? 0)])->all(),
                'venues' => Venue::query()->count(),
                'devices' => ['total' => (int) $devices->sum()] + collect(EdgeDeviceStatus::cases())->mapWithKeys(fn ($s) => [$s->value => (int) ($devices[$s->value] ?? 0)])->all(),
                'cameras' => Camera::query()->count(),
                'events_last_24h' => TableEvent::query()->where('occurred_at', '>=', now()->subDay())->count(),
                'queues' => $queues,
                'server_time' => Iso::format(now()),
            ]]);
        });
    }

    /**
     * POST /admin/impersonate/{user}: a 30-minute token of that user for support; audited; never for super admins.
     */
    public function impersonate(Request $request, int $user): JsonResponse
    {
        return Tenant::withoutScope(function () use ($request, $user): JsonResponse {
            $target = User::query()->findOrFail($user);
            if ($target->is_super_admin) {
                throw ApiException::forbidden(__('errors.impersonation_forbidden'));
            }

            $expires = now()->addMinutes(self::IMPERSONATION_MINUTES);
            $token = $target->createToken('impersonation:'.$request->user()->id, ['*'], $expires)->plainTextToken;
            $orgId = $target->memberships()->value('organization_id');
            Audit::log('admin.impersonate', $target, null, ['admin_id' => $request->user()->id, 'expires_at' => Iso::format($expires)], $orgId);

            return response()->json(['data' => [
                'token' => $token,
                'expires_at' => Iso::format($expires),
                'user' => ['id' => $target->id, 'name' => $target->name, 'email' => $target->email],
                'impersonated_by' => ['id' => $request->user()->id, 'name' => $request->user()->name],
            ]], 201);
        });
    }

    /** @return array<string, mixed> */
    private function describeOrganization(Organization $o): array
    {
        return [
            'id' => $o->id,
            'name' => $o->name,
            'slug' => $o->slug,
            'status' => $o->status->value,
            'plan' => $o->plan ? ['id' => $o->plan->id, 'code' => $o->plan->code] : null,
            'trial_ends_at' => Iso::format($o->trial_ends_at),
            'suspended_at' => Iso::format($o->suspended_at),
            'venues_count' => $o->venues_count ?? null,
            'members_count' => $o->memberships_count ?? null,
            'created_at' => Iso::format($o->created_at),
        ];
    }
}
