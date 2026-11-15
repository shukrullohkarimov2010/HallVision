<?php

namespace App\Services\Team;

use App\Enums\Role;
use App\Exceptions\ApiException;
use App\Mail\InvitationMail;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\User;
use App\Services\Audit;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/** Invitation lifecycle: create (+ e-mail), read by token, accept. Tokens are stored only as SHA-256 hashes. */
class InvitationService
{
    public const TTL_DAYS = 7;

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function acceptUrl(string $token): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/accept-invite?'.http_build_query(['token' => $token]);
    }

    /**
     * @param  array{venue_id?: int|null, email?: string|null, phone?: string|null, role: Role}  $data
     * @return array{0: Invitation, 1: string} the invitation and the plain token (shown once)
     */
    public function create(array $data, User $inviter): array
    {
        $email = isset($data['email']) ? mb_strtolower($data['email']) : null;
        $phone = $email ? null : ($data['phone'] ?? null);
        $venueId = $data['venue_id'] ?? null;

        $existing = User::query()
            ->when($email, fn ($q) => $q->where('email', $email), fn ($q) => $q->where('phone', $phone))
            ->first();
        if ($existing && $existing->memberships()
            ->where('organization_id', Tenant::id())
            ->where('role', $data['role']->value)
            ->where('venue_id', $venueId)
            ->exists()) {
            $field = $email ? 'email' : 'phone';
            throw ApiException::validation(__('errors.already_member'), [$field => [__('errors.already_member')]]);
        }

        $token = Str::random(48);

        $invitation = DB::transaction(function () use ($data, $inviter, $email, $phone, $venueId, $token): Invitation {
            // A new invitation supersedes pending ones for the same contact and scope.
            Invitation::query()
                ->whereNull('accepted_at')
                ->where('role', $data['role']->value)
                ->where('venue_id', $venueId)
                ->when($email, fn ($q) => $q->where('email', $email), fn ($q) => $q->where('phone', $phone))
                ->delete();

            return Invitation::create([
                'venue_id' => $venueId,
                'email' => $email,
                'phone' => $phone,
                'role' => $data['role'],
                'token_hash' => self::hash($token),
                'expires_at' => now()->addDays(self::TTL_DAYS),
                'invited_by' => $inviter->id,
            ]);
        });

        Audit::log('invitation.created', $invitation, null, [
            'email' => $email, 'phone' => $phone, 'role' => $data['role']->value, 'venue_id' => $venueId,
        ]);

        if ($email) {
            Mail::to($email)->locale(app()->getLocale())->send(new InvitationMail($invitation, $inviter, self::acceptUrl($token)));
        }

        return [$invitation, $token];
    }

    /** Public lookup. Unknown token -> 404; expired / accepted invitations are returned with their status. */
    public function findByToken(string $token): Invitation
    {
        $invitation = Tenant::withoutScope(fn () => Invitation::query()
            ->with(['organization:id,name', 'venue:id,name'])
            ->where('token_hash', self::hash($token))
            ->first());

        return $invitation ?? throw ApiException::notFound();
    }

    public static function status(Invitation $invitation): string
    {
        return match (true) {
            $invitation->accepted_at !== null => 'accepted',
            $invitation->expires_at->isPast() => 'expired',
            default => 'pending',
        };
    }

    /** Creates the user (or authenticates an existing one by password) and the membership. */
    public function accept(string $token, string $name, string $password): User
    {
        return DB::transaction(function () use ($token, $name, $password): User {
            $invitation = Tenant::withoutScope(fn () => Invitation::query()
                ->where('token_hash', self::hash($token))
                ->lockForUpdate()
                ->first());
            if (! $invitation) {
                throw ApiException::notFound();
            }
            if (self::status($invitation) !== 'pending') {
                throw ApiException::conflict(__('errors.invitation_unavailable'));
            }

            $user = User::withTrashed()
                ->when($invitation->email, fn ($q) => $q->where('email', $invitation->email), fn ($q) => $q->where('phone', $invitation->phone))
                ->first();

            if ($user?->trashed()) {
                throw ApiException::conflict(__('errors.invitation_unavailable'));
            }
            if ($user) {
                // The token proves control of the contact, not of the account: an existing user must confirm the password.
                if (! Hash::check($password, $user->password)) {
                    throw ApiException::validation(__('errors.invalid_credentials'), ['password' => [__('errors.invalid_credentials')]]);
                }
            } else {
                Validator::make(['password' => $password], ['password' => [Password::min(10)->letters()->numbers()]])->validate();
                $user = User::create([
                    'name' => $name,
                    'email' => $invitation->email,
                    'phone' => $invitation->phone,
                    'password' => $password,
                    'locale' => app()->getLocale(),
                ]);
            }

            Tenant::runAs($invitation->organization_id, function () use ($invitation, $user): void {
                Membership::firstOrCreate([
                    'user_id' => $user->id,
                    'venue_id' => $invitation->venue_id,
                    'role' => $invitation->role,
                ]);
            });

            $invitation->forceFill(['accepted_at' => now()])->save();
            Audit::log('invitation.accepted', $invitation, null, [
                'user_id' => $user->id, 'role' => $invitation->role->value, 'venue_id' => $invitation->venue_id,
            ], $invitation->organization_id);

            return $user;
        });
    }
}
