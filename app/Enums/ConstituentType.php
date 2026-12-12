<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum ConstituentType: string implements HasLabel
{
    case Individual = 'individual';
    case Organization = 'organization';

    public function getLabel(): string
    {
        return match ($this) {
            self::Individual => 'Individual',
            self::Organization => 'Organization',
        };
    }
}
