<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum CustomFieldEntity: string implements HasLabel
{
    case Constituent = 'constituent';
    case Household = 'household';
    case Gift = 'gift';

    public function getLabel(): string
    {
        return match ($this) {
            self::Constituent => 'Constituent',
            self::Household => 'Household',
            self::Gift => 'Gift',
        };
    }
}
