<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\User;

/**
 * Mandatory 2FA for owners and super admins (docs/01 section 8). "After the first setup": a new account gets a
 * grace period (`hallvision.two_factor_grace_days`, default 7) to finish onboarding; after that every request outside
 * the 2FA setup endpoints answers 403 two_factor_required until 2FA is confirmed. Such users cannot switch it off.
 */
final class TwoFactorPolicy
{
    public static function required(User $user): bool
    {
        if (! config('hallvision.enforce_two_factor')) {
            return false;
        }

        return $user->is_super_admin || $user->memberships()->where('role', Role::Owner->value)->exists();
    }

    /** The account must have 2FA now (required, not enabled, grace period over). */
    public static function blocks(User $user): bool
    {
        if ($user->hasTwoFactorEnabled() || ! self::required($user)) {
            return false;
        }

        $graceDays = (int) config('hallvision.two_factor_grace_days');

        return $user->created_at === null || $user->created_at->copy()->addDays($graceDays)->isPast();
    }
}
