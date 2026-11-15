<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Password;

class PasswordController extends Controller
{
    /** Always answers 204 so account existence is not disclosed. Phone reset is reserved for V2. */
    public function forgot(ForgotPasswordRequest $request): JsonResponse
    {
        $login = mb_strtolower($request->string('login')->trim()->toString());
        if (str_contains($login, '@')) {
            Password::sendResetLink(['email' => $login]);
        }

        return response()->json(null, 204);
    }

    public function reset(ResetPasswordRequest $request): JsonResponse
    {
        $status = Password::reset(
            [
                'email' => mb_strtolower($request->string('login')->trim()->toString()),
                'token' => $request->string('token')->toString(),
                'password' => $request->string('password')->toString(),
            ],
            function (User $user, string $password): void {
                $user->forceFill(['password' => $password])->save();
                $user->tokens()->delete(); // sign out everywhere
                event(new PasswordReset($user));
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ApiException::validation(__('errors.invalid_reset_token'), ['token' => [__('errors.invalid_reset_token')]]);
        }

        return response()->json(null, 204);
    }
}
