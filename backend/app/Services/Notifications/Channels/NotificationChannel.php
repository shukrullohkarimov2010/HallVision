<?php

namespace App\Services\Notifications\Channels;

use App\Models\Notification;
use App\Models\PushToken;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * A delivery channel (docs/06 section 4.4): fcm, webpush, screen; telegram/sms/email are reserved stubs.
 * Implementations never throw for delivery problems: they report them in the result.
 */
interface NotificationChannel
{
    /** @param  Collection<int, PushToken>  $tokens  the user's tokens of this channel's platforms */
    public function send(Notification $notification, User $user, Collection $tokens): ChannelResult;
}
