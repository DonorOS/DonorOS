<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum HouseholdRole: string implements HasLabel
{
    case Primary = 'primary';
    case Spouse = 'spouse';
    case Child = 'child';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Primary => 'Primary',
            self::Spouse => 'Spouse',
            self::Child => 'Child',
            self::Other => 'Other',
        };
    }
}
