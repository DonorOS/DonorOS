<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum FundRestriction: string implements HasColor, HasLabel
{
    case Unrestricted = 'unrestricted';
    case Restricted = 'restricted';

    public function getLabel(): string
    {
        return match ($this) {
            self::Unrestricted => 'Unrestricted',
            self::Restricted => 'Restricted',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Unrestricted => 'gray',
            self::Restricted => 'info',
        };
    }
}
