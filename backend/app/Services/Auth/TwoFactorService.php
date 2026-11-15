<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

class TwoFactorService
{
    public const RECOVERY_CODE_COUNT = 8;

    public function __construct(private readonly Google2FA $google2fa) {}

    /**
     * Starts enrollment: stores a fresh (unconfirmed) secret.
     *
     * @return array{secret: string, otpauth_url: string}
     */
    public function enable(User $user): array
    {
        $secret = $this->google2fa->generateSecretKey();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null])->save();

        $holder = $user->email ?? $user->phone ?? (string) $user->id;

        return ['secret' => $secret, 'otpauth_url' => $this->google2fa->getQRCodeUrl(config('app.name'), $holder, $secret)];
    }

    /**
     * Confirms enrollment with a TOTP code. Returns the plain recovery codes (shown once) or null on a wrong code.
     *
     * @return list<string>|null
     */
    public function confirm(User $user, string $code): ?array
    {
        if (! $user->two_factor_secret || $user->hasTwoFactorEnabled() || ! $this->verifyTotp($user, $code)) {
            return null;
        }

        $codes = collect(range(1, self::RECOVERY_CODE_COUNT))
            ->map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)))
            ->all();

        $user->forceFill([
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => json_encode($codes),
        ])->save();

        return $codes;
    }

    /** Accepts either a 6-digit TOTP code or a one-time recovery code. */
    public function verify(User $user, string $code): bool
    {
        if (! $user->hasTwoFactorEnabled()) {
            return false;
        }

        if (preg_match('/^\d{6}$/', $code) === 1) {
            return $this->verifyTotp($user, $code);
        }

        return $this->consumeRecoveryCode($user, $code);
    }

    public function disable(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();
    }

    private function verifyTotp(User $user, string $code): bool
    {
        return (bool) $this->google2fa->verifyKey((string) $user->two_factor_secret, $code, 1);
    }

    private function consumeRecoveryCode(User $user, string $code): bool
    {
        /** @var list<string> $codes */
        $codes = json_decode((string) $user->two_factor_recovery_codes, true) ?: [];
        $needle = Str::lower(trim($code));

        foreach ($codes as $i => $stored) {
            if (hash_equals($stored, $needle)) {
                unset($codes[$i]);
                $user->forceFill(['two_factor_recovery_codes' => json_encode(array_values($codes))])->save();

                return true;
            }
        }

        return false;
    }
}
