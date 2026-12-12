<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum EmailType: string implements HasLabel
{
    case Personal = 'personal';
    case Work = 'work';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Personal => 'Personal',
            self::Work => 'Work',
            self::Other => 'Other',
        };
    }
}
