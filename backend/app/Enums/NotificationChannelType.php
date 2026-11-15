<?php

namespace App\Enums;

use App\Enums\Concerns\HasValues;

enum NotificationChannelType: string
{
    use HasValues;

    case Fcm = 'fcm';
    case Webpush = 'webpush';
    case Screen = 'screen';
    case Telegram = 'telegram';
    case Sms = 'sms';
    case Email = 'email';
}
