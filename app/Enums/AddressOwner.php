<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Who a person's postal address belongs to: everyone in their household, or
 * the person alone.
 */
enum AddressOwner: string implements HasLabel
{
    case Household = 'household';
    case Constituent = 'constituent';

    public function getLabel(): string
    {
        return match ($this) {
            self::Household => 'The whole household',
            self::Constituent => 'This person only',
        };
    }
}
