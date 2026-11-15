<?php

namespace App\Services\Notifications\Channels;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Collection;

/** telegram / sms / email: reserved for V2 (docs/06 section 4.4); the interface exists, delivery is suppressed. */
class StubChannel implements NotificationChannel
{
    public function send(Notification $notification, User $user, Collection $tokens): ChannelResult
    {
        return ChannelResult::suppressed('channel_not_available');
    }
}
