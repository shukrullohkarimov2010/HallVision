<?php

namespace App\Services\Notifications\Channels;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Collection;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Messaging\CloudMessage;
use Throwable;

/** Firebase Cloud Messaging for the iOS / Android app (docs/06 section 4.4). Not configured -> suppressed. */
class FcmChannel implements NotificationChannel
{
    public function send(Notification $notification, User $user, Collection $tokens): ChannelResult
    {
        $credentials = config('hallvision.notifications.fcm_credentials');
        if (! is_string($credentials) || $credentials === '') {
            return ChannelResult::suppressed('fcm_not_configured');
        }

        try {
            $messaging = (new Factory)->withServiceAccount($credentials)->createMessaging();
        } catch (Throwable $e) {
            return ChannelResult::failed('fcm_init: '.class_basename($e));
        }

        $sent = 0;
        $invalid = [];
        $lastError = null;
        foreach ($tokens as $token) {
            try {
                $messaging->send(CloudMessage::fromArray(self::message($notification, $token->token)));
                $sent++;
            } catch (NotFound) {
                $invalid[] = $token->id; // UNREGISTERED: the app was removed, forget the token
            } catch (Throwable $e) {
                $lastError = class_basename($e);
            }
        }

        return $sent > 0 ? ChannelResult::sent($invalid) : ChannelResult::failed($lastError ?? 'no_valid_tokens', $invalid);
    }

    /**
     * The FCM message: notification + string-only data; Android channel `alerts` with alert.wav, iOS priority 10 with alert.caf.
     *
     * @return array<string, mixed>
     */
    public static function message(Notification $notification, string $token): array
    {
        return [
            'token' => $token,
            'notification' => ['title' => $notification->title, 'body' => $notification->body],
            'data' => array_map(fn ($v) => is_scalar($v) || $v === null ? (string) $v : (string) json_encode($v), ($notification->data ?? []) + ['notification_id' => $notification->id]),
            'android' => ['priority' => 'high', 'notification' => ['channel_id' => 'alerts', 'sound' => 'alert.wav']],
            'apns' => ['headers' => ['apns-priority' => '10'], 'payload' => ['aps' => ['sound' => 'alert.caf']]],
        ];
    }
}
