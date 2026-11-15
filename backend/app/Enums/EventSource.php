<?php

namespace App\Enums;

use App\Enums\Concerns\HasValues;

enum EventSource: string
{
    use HasValues;

    case Ai = 'ai';
    case Manual = 'manual';
    case App = 'app';
    case System = 'system';
}
