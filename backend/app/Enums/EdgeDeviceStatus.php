<?php

namespace App\Enums;

use App\Enums\Concerns\HasValues;

enum EdgeDeviceStatus: string
{
    use HasValues;

    case Pending = 'pending';
    case Online = 'online';
    case Offline = 'offline';
    case Disabled = 'disabled';
}
