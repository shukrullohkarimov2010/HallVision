<?php

namespace App\Enums;

use App\Enums\Concerns\HasValues;

enum Role: string
{
    use HasValues;

    case Owner = 'owner';
    case Manager = 'manager';
    case Host = 'host';
    case Waiter = 'waiter';
    case Installer = 'installer';
}
