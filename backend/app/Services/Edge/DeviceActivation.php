<?php

namespace App\Services\Edge;

use App\Enums\EdgeDeviceStatus;
use App\Exceptions\ApiException;
use App\Models\EdgeDevice;
use App\Models\Organization;
use App\Services\Audit;
use App\Services\Billing\PlanLimits;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One-time activation codes and device tokens (docs/03 section 10).
 * Codes and tokens are stored only as SHA-256 hashes and are shown to the user exactly once.
 */
final class DeviceActivation
{
    /** A-Z and 2-9 without the look-alikes 0 O 1 I L (31 symbols). */
    public const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public const CODE_LENGTH = 8;

    /** Fixed token of the seeded demo device (APP_ENV=local only). */
    public const DEMO_TOKEN = 'hv_demo_token';

    public const CODE_TTL_HOURS = 24;

    public const POLL_INTERVAL_SEC = 5;

    public const HEARTBEAT_INTERVAL_SEC = 30;

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    public static function generateCode(): string
    {
        $max = strlen(self::ALPHABET) - 1;
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, $max)];
        }

        return $code;
    }

    /** Normalizes user input (case, spaces, dashes) to the canonical code. */
    public static function normalize(string $code): string
    {
        return strtoupper(preg_replace('/[\s-]+/', '', $code) ?? '');
    }

    /** Creates a fresh code for the device, invalidating the previous one. Returns the plain code. */
    public function issueCode(EdgeDevice $device): string
    {
        do {
            $code = self::generateCode();
            $hash = self::hash($code);
            $taken = Tenant::withoutScope(fn () => EdgeDevice::query()->where('activation_code_hash', $hash)->exists());
        } while ($taken);

        $device->forceFill([
            'activation_code_hash' => $hash,
            'activation_expires_at' => now()->addHours(self::CODE_TTL_HOURS),
        ])->save();

        return $code;
    }

    /**
     * Exchanges a valid code for a device token. The code is consumed in the same transaction.
     *
     * @param  array<string, mixed>  $capabilities
     * @return array{device_id: int, device_token: string, poll_interval_sec: int, heartbeat_interval_sec: int}
     */
    public function activate(string $code, ?string $hostname, ?string $agentVersion, array $capabilities, ?string $ip): array
    {
        $normalized = self::normalize($code);
        if (strlen($normalized) !== self::CODE_LENGTH || strspn($normalized, self::ALPHABET) !== self::CODE_LENGTH) {
            throw ApiException::invalidActivationCode();
        }

        return DB::transaction(function () use ($normalized, $hostname, $agentVersion, $capabilities, $ip): array {
            $device = Tenant::withoutScope(fn () => EdgeDevice::query()
                ->where('activation_code_hash', self::hash($normalized))
                ->where('activation_expires_at', '>', now())
                ->where('status', '!=', EdgeDeviceStatus::Disabled->value)
                ->lockForUpdate()
                ->first());

            if (! $device) {
                throw ApiException::invalidActivationCode();
            }

            $organization = Tenant::withoutScope(fn () => Organization::query()->find($device->organization_id));
            if (! $organization || ! PlanLimits::isOperational($organization)) {
                throw ApiException::deviceNotActivated('subscription');
            }

            $token = 'hv_'.$device->id.'_'.Str::random(40);
            $metrics = $device->metrics ?? [];
            $metrics['hostname'] = $hostname;
            $metrics['capabilities'] = $capabilities;

            $device->forceFill([
                'token_hash' => self::hash($token),
                'activation_code_hash' => null,
                'activation_expires_at' => null,
                'agent_version' => $agentVersion,
                'ip' => $ip,
                'metrics' => $metrics,
            ])->save();

            Audit::log('edge_device.activated', $device, null, ['hostname' => $hostname, 'agent_version' => $agentVersion], $device->organization_id);

            return [
                'device_id' => $device->id,
                'device_token' => $token,
                'poll_interval_sec' => self::POLL_INTERVAL_SEC,
                'heartbeat_interval_sec' => self::HEARTBEAT_INTERVAL_SEC,
            ];
        });
    }

    /** Resolves a bearer token (`hv_<id>_<secret>`) to its device, or null. */
    public static function deviceForToken(?string $token): ?EdgeDevice
    {
        // The demo box of `make seed-demo` uses a fixed token (docs/08 section 2), accepted only on a local machine.
        if ($token === self::DEMO_TOKEN && app()->environment('local')) {
            return Tenant::withoutScope(fn () => EdgeDevice::query()->where('token_hash', self::hash($token))->first());
        }

        if ($token === null || preg_match('/^hv_(\d+)_[A-Za-z0-9]{40}$/', $token, $m) !== 1) {
            return null;
        }

        $device = Tenant::withoutScope(fn () => EdgeDevice::query()->where('token_hash', self::hash($token))->first());

        return $device && $device->id === (int) $m[1] ? $device : null;
    }
}
