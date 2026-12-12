<?php

declare(strict_types=1);

namespace App\Enums;

enum PledgeStatus: string
{
    case Active = 'active';
    case Fulfilled = 'fulfilled';
    case WrittenOff = 'written_off';
    case Canceled = 'canceled';
}
