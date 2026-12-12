<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum TimelineFilter: string implements HasLabel
{
    case All = 'all';
    case Gifts = 'gifts';
    case SoftCredits = 'soft_credits';
    case Interactions = 'interactions';

    public function getLabel(): string
    {
        return match ($this) {
            self::All => 'Everything',
            self::Gifts => 'Gifts',
            self::SoftCredits => 'Soft credits',
            self::Interactions => 'Notes and tasks',
        };
    }
}
