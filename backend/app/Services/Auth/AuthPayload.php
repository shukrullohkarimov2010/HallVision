<?php

namespace App\Services\Auth;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Carbon;

/** Builds the login-like response object shared by login, register, 2FA verify and invitation accept. */
class AuthPayload
{
    public const TOKEN_TTL_DAYS = 30;

    /** @return array<string, mixed> */
    public function withToken(User $user, string $deviceName = 'web'): array
    {
        $user->forceFill(['last_login_at' => Carbon::now()])->save();
        $token = $user->createToken($deviceName, ['*'], now()->addDays(self::TOKEN_TTL_DAYS))->plainTextToken;

        return ['token' => $token, ...$this->describe($user), 'requires_two_factor' => false];
    }

    /** @return array<string, mixed> */
    public function describe(User $user): array
    {
        $memberships = $user->memberships()->get();
        $orgIds = $memberships->pluck('organization_id')->unique()->all();

        $organizations = Organization::query()
            ->with('plan:id,code')
            ->whereIn('id', $orgIds)
            ->orderBy('id')
            ->get()
            ->map(fn (Organization $o): array => [
                'id' => $o->id,
                'name' => $o->name,
                'plan' => $o->plan?->code,
                'status' => $o->status->value,
            ])->values()->all();

        return [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'locale' => $user->locale,
                'is_super_admin' => $user->is_super_admin,
                'two_factor_enabled' => $user->hasTwoFactorEnabled(),
                'memberships' => $memberships->map(fn ($m) => [
                    'organization_id' => $m->organization_id,
                    'venue_id' => $m->venue_id,
                    'role' => $m->role->value,
                ])->values()->all(),
            ],
            'organizations' => $organizations,
        ];
    }
}
