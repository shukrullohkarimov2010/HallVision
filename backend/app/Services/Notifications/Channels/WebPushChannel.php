<?php

namespace App\Services\Notifications\Channels;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Collection;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Throwable;

/** Web Push (VAPID) for the waiter PWA (docs/06 section 4.4). Not configured -> suppressed. */
class WebPushChannel implements NotificationChannel
{
    public function send(Notification $notification, User $user, Collection $tokens): ChannelResult
    {
        $vapid = (array) config('hallvision.notifications.vapid');
        if (empty($vapid['public_key']) || empty($vapid['private_key'])) {
            return ChannelResult::suppressed('webpush_not_configured');
        }

        try {
            $webPush = new WebPush(['VAPID' => [
                'subject' => $vapid['subject'] ?: (string) config('app.url'),
                'publicKey' => $vapid['public_key'],
                'privateKey' => $vapid['private_key'],
            ]]);
            $payload = (string) json_encode(self::payload($notification));
            $byEndpoint = [];
            foreach ($tokens as $token) {
                $sub = $token->subscription ?? ['endpoint' => $token->token];
                $webPush->queueNotification(Subscription::create($sub), $payload);
                $byEndpoint[(string) ($sub['endpoint'] ?? $token->token)] = $token->id;
            }

            $sent = 0;
            $invalid = [];
            foreach ($webPush->flush() as $report) {
                if ($report->isSuccess()) {
                    $sent++;
                } elseif ($report->isSubscriptionExpired()) { // 404 / 410
                    $invalid[] = $byEndpoint[$report->getEndpoint()] ?? null;
                }
            }
            $invalid = array_values(array_filter($invalid));

            return $sent > 0 ? ChannelResult::sent($invalid) : ChannelResult::failed('webpush_rejected', $invalid);
        } catch (Throwable $e) {
            return ChannelResult::failed('webpush: '.class_basename($e));
        }
    }

    /**
     * The push payload: one tag per table and alert type, so a repeat replaces the previous notification on the phone.
     *
     * @return array<string, mixed>
     */
    public static function payload(Notification $notification): array
    {
        $data = $notification->data ?? [];

        return [
            'title' => $notification->title,
            'body' => $notification->body,
            'data' => $data + ['notification_id' => $notification->id],
            'tag' => 'table-'.($notification->table_id ?? ($data['device_id'] ?? $data['camera_id'] ?? 'venue')).'-'.$notification->type,
            'renotify' => true,
            'requireInteraction' => true,
            'actions' => [['action' => 'accept'], ['action' => 'on_my_way']],
        ];
    }
}
