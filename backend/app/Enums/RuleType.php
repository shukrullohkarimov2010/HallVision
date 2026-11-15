<?php

namespace App\Enums;

use App\Enums\Concerns\HasValues;

enum RuleType: string
{
    use HasValues;

    case WaitExceeded = 'wait_exceeded';
    case CleaningExceeded = 'cleaning_exceeded';
    case LongStay = 'long_stay';
    case DeviceOffline = 'device_offline';
    case CameraOffline = 'camera_offline';
}
