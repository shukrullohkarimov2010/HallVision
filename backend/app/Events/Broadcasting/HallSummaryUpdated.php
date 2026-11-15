<?php

namespace App\Events\Broadcasting;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** `private-org.{org}.venue.{venue}.tables`: the status counters of the hall (docs/03 section 11). */
class HallSummaryUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public string $queue = 'broadcasts';

    /**
     * @param  array<string, int>  $summary
     * @param  array{table_id: int, predicted_free_at: string|null}|null  $nextFree  from the forecast (T27)
     */
    public function __construct(
        public readonly int $organizationId,
        public readonly int $venueId,
        public readonly array $summary,
        public readonly ?array $nextFree = null,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("org.{$this->organizationId}.venue.{$this->venueId}.tables");
    }

    public function broadcastAs(): string
    {
        return 'HallSummaryUpdated';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return ['summary' => $this->summary, 'next_free' => $this->nextFree];
    }
}
