<?php

namespace App\Enums;

use App\Enums\Concerns\HasValues;

enum CameraStatus: string
{
    use HasValues;

    case Unknown = 'unknown';
    case Online = 'online';
    case Offline = 'offline';
    case Degraded = 'degraded';
}
