<?php

namespace App\Services\Notifications;

use App\Models\Notification;
use App\Support\Iso;

/** Notification object of docs/03-api.md section 2 (API responses and WebSocket payloads). */
final class NotificationPresenter
{
    /** @return array<string, mixed> */
    public static function toArray(Notification $n): array
    {
        return [
            'id' => $n->id,
            'type' => $n->type,
            'title' => $n->title,
            'body' => $n->body,
            'table_id' => $n->table_id,
            'data' => (object) ($n->data ?? []),
            'status' => $n->status->value,
            'sent_at' => Iso::format($n->sent_at),
            'acknowledged_at' => Iso::format($n->acknowledged_at),
            'ack_action' => $n->ack_action?->value,
            'repeat_no' => $n->repeat_no,
        ];
    }
}
