<?php

namespace App\Services\Notifications\Channels;

use App\Enums\NotificationStatus;

final class ChannelResult
{
    /** @param  list<int>  $invalidTokenIds  tokens the provider rejected for good (UNREGISTERED, 404/410): they are deleted */
    public function __construct(
        public readonly NotificationStatus $status,
        public readonly ?string $error = null,
        public readonly array $invalidTokenIds = [],
    ) {}

    /** @param  list<int>  $invalidTokenIds */
    public static function sent(array $invalidTokenIds = []): self
    {
        return new self(NotificationStatus::Sent, null, $invalidTokenIds);
    }

    /** @param  list<int>  $invalidTokenIds */
    public static function failed(string $error, array $invalidTokenIds = []): self
    {
        return new self(NotificationStatus::Failed, $error, $invalidTokenIds);
    }

    public static function suppressed(string $reason): self
    {
        return new self(NotificationStatus::Suppressed, $reason);
    }
}
