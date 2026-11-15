<?php

namespace App\Enums;

use App\Enums\Concerns\HasValues;

enum AckAction: string
{
    use HasValues;

    case Accepted = 'accepted';
    case OnMyWay = 'on_my_way';
    case FalseAlarm = 'false_alarm';
}
