<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum AddressType: string implements HasLabel
{
    case Home = 'home';
    case Work = 'work';
    case Seasonal = 'seasonal';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Home => 'Home',
            self::Work => 'Work',
            self::Seasonal => 'Seasonal',
            self::Other => 'Other',
        };
    }
}
