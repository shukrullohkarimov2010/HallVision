<?php

namespace App\Enums;

use App\Enums\Concerns\HasValues;

enum OrganizationStatus: string
{
    use HasValues;

    case Trial = 'trial';
    case Active = 'active';
    case Suspended = 'suspended';
    case Cancelled = 'cancelled';
}
