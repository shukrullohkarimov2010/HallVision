<?php

namespace App\Jobs;

use App\Models\Notification;
use App\Services\Notifications\NotificationSender;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;

/** Delivers one notification row (docs/06 section 4.2 step 3). */
class SendNotification implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [5, 30];

    public function __construct(public string $notificationId)
    {
        $this->onQueue('notifications');
    }

    public function handle(NotificationSender $sender): void
    {
        $notification = Tenant::withoutScope(fn () => Notification::query()->find($this->notificationId));
        if ($notification !== null) {
            $sender->deliver($notification);
        }
    }
}
