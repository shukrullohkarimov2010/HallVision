<?php

namespace App\Services\Tables;

use App\Enums\EventSource;
use App\Enums\EventType;
use App\Enums\TableStatus;
use Carbon\CarbonImmutable;

/** An event produced by a transition; `session` says which session row it belongs to once persisted. */
final class FsmEvent
{
    public const SESSION_CURRENT = 'current';

    public const SESSION_CLOSED = 'closed';

    public const SESSION_NONE = 'none';

    /** @param  array<string, mixed>  $payload */
    public function __construct(
        public readonly EventType $type,
        public readonly CarbonImmutable $occurredAt,
        public readonly ?TableStatus $from = null,
        public readonly ?TableStatus $to = null,
        public readonly array $payload = [],
        public readonly EventSource $source = EventSource::Ai,
        public readonly ?int $userId = null,
        public readonly string $session = self::SESSION_CURRENT,
        public readonly ?int $cameraId = null,
        public readonly ?float $confidence = null,
    ) {}
}
