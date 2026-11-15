<?php

namespace App\Services\Edge;

use App\Enums\CommandType;
use App\Models\EdgeCommand;
use App\Models\EdgeDevice;
use App\Support\Tenant;

/** Commands for edge devices (docs/02 edge_commands). Polled by the agent through GET /edge/v1/commands (T15). */
final class CommandQueue
{
    /**
     * Queues a command. When an identical command (same type and payload) is still waiting it is returned instead,
     * so impatient double-clicks in the UI do not flood the device.
     *
     * @param  array<string, mixed>  $payload
     */
    public function enqueue(EdgeDevice $device, CommandType $type, array $payload = [], ?int $createdBy = null): EdgeCommand
    {
        $pending = Tenant::withoutScope(fn () => EdgeCommand::query()
            ->where('edge_device_id', $device->id)
            ->where('type', $type->value)
            ->whereIn('status', ['pending', 'sent'])
            ->where('created_at', '>=', now()->subMinutes(2))
            ->get()
            ->first(fn (EdgeCommand $c) => $c->payload == $payload));
        if ($pending) {
            return $pending;
        }

        return Tenant::withoutScope(fn () => EdgeCommand::create([
            'organization_id' => $device->organization_id,
            'edge_device_id' => $device->id,
            'type' => $type,
            'payload' => $payload,
            'status' => 'pending',
            'created_by' => $createdBy,
        ]));
    }
}
