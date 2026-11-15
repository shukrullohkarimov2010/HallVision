<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PushToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** POST / DELETE /devices/push-token (docs/03 section 5): a device registers where its pushes go. */
class PushTokenController extends Controller
{
    /** Upsert by token: a phone that changed hands now belongs to the current user. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'platform' => ['required', 'in:ios,android,web'],
            'token' => ['required', 'string', 'max:4096'],
            'subscription' => ['required_if:platform,web', 'nullable', 'array'],
            'subscription.endpoint' => ['required_with:subscription', 'url', 'max:2048'],
            'subscription.keys.p256dh' => ['required_with:subscription', 'string', 'max:255'],
            'subscription.keys.auth' => ['required_with:subscription', 'string', 'max:255'],
            'device_name' => ['nullable', 'string', 'max:120'],
        ]);
        $user = $request->user();

        $token = PushToken::query()->updateOrCreate(['token' => $data['token']], [
            'user_id' => $user->id,
            'platform' => $data['platform'],
            'subscription' => $data['subscription'] ?? null,
            'device_name' => $data['device_name'] ?? null,
            'locale' => $user->locale,
            'last_used_at' => now(),
        ]);

        return response()->json(['data' => [
            'id' => $token->id,
            'platform' => $token->platform,
            'device_name' => $token->device_name,
        ]], $token->wasRecentlyCreated ? 201 : 200);
    }

    /** Removes the token of the current user (sign-out on the device). */
    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:4096']]);
        PushToken::query()->where('user_id', $request->user()->id)->where('token', $data['token'])->delete();

        return response()->json(null, 204);
    }
}
