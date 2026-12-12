<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Whose records a constituent's profile shows: the person, or everyone in
 * their household.
 */
enum ProfileScope: string implements HasLabel
{
    case Individual = 'individual';
    case Household = 'household';

    public function getLabel(): string
    {
        return match ($this) {
            self::Individual => 'Individual',
            self::Household => 'Household',
        };
    }
}
