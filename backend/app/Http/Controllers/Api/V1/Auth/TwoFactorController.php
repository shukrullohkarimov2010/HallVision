<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\PasswordConfirmationRequest;
use App\Http\Requests\Auth\TwoFactorCodeRequest;
use App\Services\Auth\TwoFactorService;
use App\Support\TwoFactorPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class TwoFactorController extends Controller
{
    public function __construct(private readonly TwoFactorService $twoFactor) {}

    public function enable(Request $request): JsonResponse
    {
        if ($request->user()->hasTwoFactorEnabled()) {
            throw ApiException::conflict();
        }

        return response()->json(['data' => $this->twoFactor->enable($request->user())]);
    }

    public function confirm(TwoFactorCodeRequest $request): JsonResponse
    {
        $codes = $this->twoFactor->confirm($request->user(), $request->string('code')->trim()->toString());

        if ($codes === null) {
            throw ApiException::validation(__('errors.invalid_code'), ['code' => [__('errors.invalid_code')]]);
        }

        return response()->json(['data' => ['recovery_codes' => $codes]]);
    }

    public function disable(PasswordConfirmationRequest $request): JsonResponse
    {
        $user = $request->user();
        if (! Hash::check($request->string('password')->toString(), $user->password)) {
            throw ApiException::invalidCredentials();
        }

        // Owners and super admins must keep 2FA on (docs/01 section 8).
        if (TwoFactorPolicy::required($user)) {
            throw ApiException::twoFactorRequired();
        }

        $this->twoFactor->disable($user);

        return response()->json(null, 204);
    }
}
