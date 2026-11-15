<?php

namespace App\Enums;

use App\Enums\Concerns\HasValues;

enum CommandType: string
{
    use HasValues;

    case RestartCamera = 'restart_camera';
    case RefreshConfig = 'refresh_config';
    case Snapshot = 'snapshot';
    case TestCamera = 'test_camera';
    case CaptureClip = 'capture_clip';
    case UploadLogs = 'upload_logs';
    case Reboot = 'reboot';
}
