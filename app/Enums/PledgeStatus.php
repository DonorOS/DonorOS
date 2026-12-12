<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum PledgeStatus: string implements HasColor, HasLabel
{
    case Active = 'active';
    case Fulfilled = 'fulfilled';
    case WrittenOff = 'written_off';
    case Canceled = 'canceled';

    public function getLabel(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::Fulfilled => 'Fulfilled',
            self::WrittenOff => 'Written off',
            self::Canceled => 'Canceled',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Active => 'info',
            self::Fulfilled => 'success',
            self::WrittenOff => 'warning',
            self::Canceled => 'gray',
        };
    }
}
