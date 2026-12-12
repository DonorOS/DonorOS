<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum GiftEntryType: string implements HasColor, HasLabel
{
    case Gift = 'gift';
    case Reversal = 'reversal';

    public function getLabel(): string
    {
        return match ($this) {
            self::Gift => 'Gift',
            self::Reversal => 'Reversal',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Gift => 'gray',
            self::Reversal => 'warning',
        };
    }
}
