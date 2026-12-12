<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum TimelineEntryType: string implements HasLabel
{
    case Gift = 'gift';
    case SoftCredit = 'soft_credit';
    case Interaction = 'interaction';

    public function getLabel(): string
    {
        return match ($this) {
            self::Gift => 'Gift',
            self::SoftCredit => 'Soft credit',
            self::Interaction => 'Interaction',
        };
    }
}
