<?php

namespace App\Enums;

use App\Enums\Concerns\HasValues;

enum NotificationStatus: string
{
    use HasValues;

    case Queued = 'queued';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Failed = 'failed';
    case Suppressed = 'suppressed';
}
