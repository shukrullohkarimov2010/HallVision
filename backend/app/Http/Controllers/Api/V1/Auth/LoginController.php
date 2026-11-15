<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\TwoFactorCodeRequest;
use App\Models\User;
use App\Services\Auth\AuthPayload;
use App\Services\Auth\LoginThrottle;
use App\Services\Auth\TwoFactorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class LoginController extends Controller
{
    private const CHALLENGE_TTL = 300;

    public function __construct(
        private readonly AuthPayload $payload,
        private readonly LoginThrottle $throttle,
        private readonly TwoFactorService $twoFactor,
    ) {}

    /** Password login. With 2FA enabled, returns a challenge instead of a token. */
    public function login(LoginRequest $request): JsonResponse
    {
        $login = $request->string('login')->trim()->toString();
        $key = $this->throttle->key('login', (string) $request->ip(), $login);
        $this->throttle->ensureNotLocked($key);

        $user = $this->findByLogin($login);
        if (! $user || ! Hash::check($request->string('password')->toString(), $user->password)) {
            $this->throttle->hitFailure($key);
            throw ApiException::invalidCredentials();
        }
        $this->throttle->clear($key);

        $device = $request->string('device_name', 'web')->toString();

        if ($user->hasTwoFactorEnabled()) {
            $challenge = Str::random(40);
            Cache::put("2fa:challenge:$challenge", ['user_id' => $user->id, 'device' => $device], self::CHALLENGE_TTL);

            return response()->json(['data' => ['requires_two_factor' => true, 'challenge_id' => $challenge]]);
        }

        return response()->json(['data' => $this->payload->withToken($user, $device)]);
    }

    /** Second step: TOTP or recovery code. */
    public function verifyTwoFactor(TwoFactorCodeRequest $request): JsonResponse
    {
        $challengeId = $request->string('challenge_id')->toString();
        $key = $this->throttle->key('2fa', (string) $request->ip(), $challengeId);
        $this->throttle->ensureNotLocked($key);

        /** @var array{user_id: int, device: string}|null $challenge */
        $challenge = Cache::get("2fa:challenge:$challengeId");
        $user = $challenge ? User::find($challenge['user_id']) : null;

        if (! $user || ! $this->twoFactor->verify($user, $request->string('code')->trim()->toString())) {
            $this->throttle->hitFailure($key);
            throw ApiException::invalidCredentials();
        }

        $this->throttle->clear($key);
        Cache::forget("2fa:challenge:$challengeId");

        return response()->json(['data' => $this->payload->withToken($user, $challenge['device'])]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()?->currentAccessToken()?->delete();

        return response()->json(null, 204);
    }

    private function findByLogin(string $login): ?User
    {
        if (str_contains($login, '@')) {
            return User::query()->where('email', mb_strtolower($login))->first();
        }

        $phone = '+'.preg_replace('/\D+/', '', $login);

        return User::query()->where('phone', $phone)->first();
    }
}
