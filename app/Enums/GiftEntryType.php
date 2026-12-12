<?php

declare(strict_types=1);

namespace App\Enums;

enum GiftEntryType: string
{
    case Gift = 'gift';
    case Reversal = 'reversal';
}
