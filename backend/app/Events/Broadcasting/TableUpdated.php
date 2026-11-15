<?php

namespace App\Events\Broadcasting;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** `private-org.{org}.venue.{venue}.tables`: one table changed (docs/03 section 11). */
class TableUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public string $queue = 'broadcasts';

    /**
     * @param  array<string, mixed>  $table  Table object (docs/03 section 2)
     * @param  array{type: string, id: int}|null  $event  the event that caused the change
     */
    public function __construct(
        public readonly int $organizationId,
        public readonly int $venueId,
        public readonly array $table,
        public readonly ?array $event = null,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("org.{$this->organizationId}.venue.{$this->venueId}.tables");
    }

    public function broadcastAs(): string
    {
        return 'TableUpdated';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return ['table' => $this->table, 'event' => $this->event];
    }
}
