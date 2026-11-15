<?php

namespace App\Services\Notifications;

use App\Enums\NotificationChannelType;
use App\Enums\NotificationStatus;
use App\Events\Broadcasting\NotificationCreated;
use App\Models\Notification;
use App\Models\PushToken;
use App\Models\User;
use App\Services\Notifications\Channels\ChannelResult;
use App\Services\Notifications\Channels\NotificationChannel;
use App\Support\Tenant;
use Throwable;

/**
 * Delivers one notification row to every device of the user: FCM for ios/android tokens, Web Push for web
 * subscriptions, and always the open app through the user's socket (`screen`). Dead tokens are removed.
 */
final class NotificationSender
{
    public static function channel(NotificationChannelType $type): NotificationChannel
    {
        return app("notifications.channel.{$type->value}");
    }

    /** The channel recorded on the row: the strongest one the user can be reached through. */
    public static function primaryChannel(User $user): NotificationChannelType
    {
        $platforms = $user->pushTokens()->pluck('platform')->all();

        return match (true) {
            array_intersect(['ios', 'android'], $platforms) !== [] => NotificationChannelType::Fcm,
            in_array('web', $platforms, true) => NotificationChannelType::Webpush,
            default => NotificationChannelType::Screen,
        };
    }

    public function deliver(Notification $notification): void
    {
        if ($notification->status !== NotificationStatus::Queued) {
            return; // already handled (retry of the job)
        }

        $user = User::query()->find($notification->user_id);
        if ($user === null) {
            $notification->forceFill(['status' => NotificationStatus::Failed, 'error' => 'user_missing'])->save();

            return;
        }

        $tokens = $user->pushTokens()->get();
        $mobile = $tokens->filter(fn (PushToken $t) => in_array($t->platform, ['ios', 'android'], true))->values();
        $web = $tokens->filter(fn (PushToken $t) => $t->platform === 'web')->values();

        /** @var list<ChannelResult> $results */
        $results = [];
        if ($mobile->isNotEmpty()) {
            $results[] = self::channel(NotificationChannelType::Fcm)->send($notification, $user, $mobile);
        }
        if ($web->isNotEmpty()) {
            $results[] = self::channel(NotificationChannelType::Webpush)->send($notification, $user, $web);
        }

        try { // the open app gets it through the socket; a dead socket server is not a failed delivery
            NotificationCreated::dispatch($user->id, NotificationPresenter::toArray($notification));
        } catch (Throwable $e) {
            report($e);
        }

        $invalid = array_merge(...array_map(fn (ChannelResult $r) => $r->invalidTokenIds, $results ?: [new ChannelResult(NotificationStatus::Sent)]));
        if ($invalid !== []) {
            PushToken::query()->whereIn('id', $invalid)->delete();
        }

        $statuses = array_map(fn (ChannelResult $r) => $r->status, $results);
        $errors = array_values(array_filter(array_map(fn (ChannelResult $r) => $r->error, $results)));
        $status = match (true) {
            $results === [], in_array(NotificationStatus::Sent, $statuses, true) => NotificationStatus::Sent, // no tokens: screen only
            collect($statuses)->every(fn ($s) => $s === NotificationStatus::Suppressed) => NotificationStatus::Suppressed,
            default => NotificationStatus::Failed,
        };

        Tenant::withoutScope(fn () => $notification->forceFill([
            'status' => $status,
            'error' => $errors === [] ? null : implode('; ', $errors),
            'sent_at' => $status === NotificationStatus::Sent ? now() : null,
        ])->save());
    }
}
