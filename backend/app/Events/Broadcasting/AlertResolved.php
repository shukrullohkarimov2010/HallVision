<?php

namespace App\Events\Broadcasting;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** `private-org.{org}.venue.{venue}.alerts`: the alert is over (service started, guests left; dispatched by T22). */
class AlertResolved implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public string $queue = 'broadcasts';

    /** @param  array<string, mixed>  $notification  Notification object (docs/03 section 2) */
    public function __construct(
        public readonly int $organizationId,
        public readonly int $venueId,
        public readonly array $notification,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("org.{$this->organizationId}.venue.{$this->venueId}.alerts");
    }

    public function broadcastAs(): string
    {
        return 'AlertResolved';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return ['notification' => $this->notification];
    }
}
