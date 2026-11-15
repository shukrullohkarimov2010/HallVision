<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Team\AcceptInvitationRequest;
use App\Http\Requests\Team\InviteRequest;
use App\Models\Invitation;
use App\Models\Venue;
use App\Services\Auth\AuthPayload;
use App\Services\Team\InvitationService;
use App\Support\Iso;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class InvitationController extends Controller
{
    public function __construct(private readonly InvitationService $invitations, private readonly AuthPayload $payload) {}

    /** POST /invitations (authenticated, tenant). The role is limited by the inviter's own rights (03 section 3). */
    public function store(InviteRequest $request): JsonResponse
    {
        $role = Role::from($request->string('role')->toString());
        $venueId = $request->filled('venue_id') ? (int) $request->input('venue_id') : null;

        // Org-wide invitation needs an org-wide membership; a venue invitation needs a membership covering that venue.
        $subject = $venueId !== null ? Venue::query()->findOrFail($venueId) : new Invitation(['venue_id' => null]);
        Gate::authorize('team.manage', [$subject, $role]);

        [$invitation, $token] = $this->invitations->create([
            'venue_id' => $venueId,
            'email' => $request->input('email'),
            'phone' => $request->input('phone'),
            'role' => $role,
        ], $request->user());

        $data = $this->describe($invitation);
        if ($invitation->email === null) {
            // Phone delivery is reserved for V2: the inviter passes the link on manually.
            $data['accept_url'] = InvitationService::acceptUrl($token);
        }

        return response()->json(['data' => $data], 201);
    }

    /** GET /invitations/{token} (public). */
    public function show(string $token): JsonResponse
    {
        $invitation = $this->invitations->findByToken($token);

        return response()->json(['data' => $this->describe($invitation) + [
            'organization' => ['id' => $invitation->organization_id, 'name' => $invitation->organization->name],
            'venue' => $invitation->venue ? ['id' => $invitation->venue->id, 'name' => $invitation->venue->name] : null,
        ]]);
    }

    /** POST /invitations/{token}/accept (public) -> same object as login. */
    public function accept(AcceptInvitationRequest $request, string $token): JsonResponse
    {
        $user = $this->invitations->accept($token, $request->string('name')->toString(), $request->string('password')->toString());

        return response()->json(['data' => $this->payload->withToken($user, $request->string('device_name', 'web')->toString())]);
    }

    /** @return array<string, mixed> */
    private function describe(Invitation $invitation): array
    {
        return [
            'id' => $invitation->id,
            'venue_id' => $invitation->venue_id,
            'email' => $invitation->email,
            'phone' => $invitation->phone,
            'role' => $invitation->role->value,
            'status' => InvitationService::status($invitation),
            'expires_at' => Iso::format($invitation->expires_at),
        ];
    }
}
