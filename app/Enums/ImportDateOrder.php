<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * How a file writes a date such as 03/04/2024.
 */
enum ImportDateOrder: string implements HasLabel
{
    case MonthFirst = 'mdy';
    case DayFirst = 'dmy';

    public function getLabel(): string
    {
        return match ($this) {
            self::MonthFirst => 'Month, day, year (03/04/2024 is March 4)',
            self::DayFirst => 'Day, month, year (03/04/2024 is 3 April)',
        };
    }
}
