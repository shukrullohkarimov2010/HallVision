<?php

namespace App\Enums;

use App\Enums\Concerns\HasValues;

enum TableStatus: string
{
    use HasValues;

    case Free = 'free';
    case Seated = 'seated';
    case Waiting = 'waiting';
    case Serving = 'serving';
    case Cleaning = 'cleaning';
    case Reserved = 'reserved';
    case Unknown = 'unknown';
}
