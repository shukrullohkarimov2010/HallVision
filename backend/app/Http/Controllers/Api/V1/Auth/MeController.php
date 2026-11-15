<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\UpdateMeRequest;
use App\Services\Auth\AuthPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MeController extends Controller
{
    public function __construct(private readonly AuthPayload $payload) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->payload->describe($request->user())]);
    }

    public function update(UpdateMeRequest $request): JsonResponse
    {
        $user = $request->user();
        $user->fill($request->safe()->only(['name', 'locale', 'password']))->save();

        return response()->json(['data' => $this->payload->describe($user->refresh())]);
    }
}
