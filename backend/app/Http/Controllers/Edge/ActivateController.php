<?php

namespace App\Http\Controllers\Edge;

use App\Http\Controllers\Controller;
use App\Services\Edge\DeviceActivation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ActivateController extends Controller
{
    public function __construct(private readonly DeviceActivation $activation) {}

    /** POST /api/edge/v1/activate (no token): one-time code -> device token, shown once. */
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'activation_code' => ['required', 'string', 'max:32'],
            'hostname' => ['nullable', 'string', 'max:120'],
            'agent_version' => ['nullable', 'string', 'max:32'],
            'capabilities' => ['nullable', 'array'],
        ]);

        return response()->json(['data' => $this->activation->activate(
            $data['activation_code'],
            $data['hostname'] ?? null,
            $data['agent_version'] ?? null,
            $data['capabilities'] ?? [],
            $request->ip(),
        )]);
    }
}
