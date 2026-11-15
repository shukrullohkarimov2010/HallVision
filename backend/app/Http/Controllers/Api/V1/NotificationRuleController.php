<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\RuleType;
use App\Http\Controllers\Controller;
use App\Models\NotificationRule;
use App\Models\Venue;
use App\Models\Zone;
use App\Services\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** /venues/{id}/notification-rules and /notification-rules/{id} (docs/03 section 5; fields of docs/02). */
class NotificationRuleController extends Controller
{
    private const RECIPIENT_ROLES = ['waiter', 'host', 'manager', 'owner'];

    private const ESCALATE_ROLES = ['manager', 'owner', 'host'];

    public function index(Request $request, Venue $venue): JsonResponse
    {
        Gate::authorize('rules.manage', $venue);

        return $this->paginated(
            NotificationRule::query()->where('venue_id', $venue->id)->orderBy('id')->paginate($this->perPage($request)),
            fn (NotificationRule $r) => $this->describe($r),
        );
    }

    public function store(Request $request, Venue $venue): JsonResponse
    {
        Gate::authorize('rules.manage', $venue);
        $data = $this->validated($request, $venue, null);

        $rule = NotificationRule::query()->create($data + ['venue_id' => $venue->id, 'organization_id' => $venue->organization_id]);
        Audit::log('notification_rule.created', $rule, null, $this->describe($rule));

        return response()->json(['data' => $this->describe($rule->refresh())], 201);
    }

    public function show(NotificationRule $notificationRule): JsonResponse
    {
        Gate::authorize('rules.manage', $notificationRule);

        return response()->json(['data' => $this->describe($notificationRule)]);
    }

    public function update(Request $request, NotificationRule $notificationRule): JsonResponse
    {
        Gate::authorize('rules.manage', $notificationRule);
        $venue = Venue::query()->findOrFail($notificationRule->venue_id);
        $data = $this->validated($request, $venue, $notificationRule);

        $before = $this->describe($notificationRule);
        $notificationRule->fill($data)->save();
        [$old, $new] = Audit::diff($before, $this->describe($notificationRule));
        if ($new !== []) {
            Audit::log('notification_rule.updated', $notificationRule, $old, $new);
        }

        return response()->json(['data' => $this->describe($notificationRule->refresh())]);
    }

    public function destroy(NotificationRule $notificationRule): JsonResponse
    {
        Gate::authorize('rules.manage', $notificationRule);
        $notificationRule->delete();
        Audit::log('notification_rule.deleted', $notificationRule, $this->describe($notificationRule), null);

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, Venue $venue, ?NotificationRule $rule): array
    {
        $req = $rule === null ? 'required' : 'sometimes';
        $type = $request->input('type', $rule?->type->value);
        $zone = $request->has('zone_id') ? $request->input('zone_id') : $rule?->zone_id;

        return $request->validate([
            'type' => [$req, Rule::enum(RuleType::class),
                // one rule per type and zone of the venue (venue-wide when zone_id is null)
                Rule::unique('notification_rules', 'type')->where('venue_id', $venue->id)
                    ->where(fn ($q) => $zone === null ? $q->whereNull('zone_id') : $q->where('zone_id', $zone))
                    ->ignore($rule?->id)],
            'zone_id' => ['sometimes', 'nullable', 'integer', Rule::exists(Zone::class, 'id')->where('venue_id', $venue->id),
                Rule::unique('notification_rules', 'zone_id')->where('venue_id', $venue->id)->where('type', $type)->ignore($rule?->id)],
            'threshold_seconds' => ['sometimes', 'nullable', 'integer', 'between:1,86400'],
            'repeat_seconds' => ['sometimes', 'nullable', 'integer', 'between:30,3600'],
            'max_repeats' => ['sometimes', 'integer', 'between:0,10'],
            'recipient_roles' => ['sometimes', 'array', 'min:1'],
            'recipient_roles.*' => ['string', 'distinct', Rule::in(self::RECIPIENT_ROLES)],
            'escalate_after_seconds' => ['sometimes', 'nullable', 'integer', 'between:60,7200'],
            'escalate_roles' => ['sometimes', 'array'],
            'escalate_roles.*' => ['string', 'distinct', Rule::in(self::ESCALATE_ROLES)],
            'quiet_hours' => ['sometimes', 'nullable', 'array'],
            'quiet_hours.from' => ['required_with:quiet_hours', 'date_format:H:i'],
            'quiet_hours.to' => ['required_with:quiet_hours', 'date_format:H:i'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    /** @return array<string, mixed> */
    private function describe(NotificationRule $r): array
    {
        return [
            'id' => $r->id,
            'venue_id' => $r->venue_id,
            'zone_id' => $r->zone_id,
            'type' => $r->type->value,
            'threshold_seconds' => $r->threshold_seconds,
            'repeat_seconds' => $r->repeat_seconds,
            'max_repeats' => $r->max_repeats,
            'recipient_roles' => $r->recipient_roles ?? [],
            'escalate_after_seconds' => $r->escalate_after_seconds,
            'escalate_roles' => $r->escalate_roles ?? [],
            'quiet_hours' => $r->quiet_hours,
            'is_active' => $r->is_active,
        ];
    }
}
