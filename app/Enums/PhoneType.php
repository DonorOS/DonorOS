<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum PhoneType: string implements HasLabel
{
    case Mobile = 'mobile';
    case Home = 'home';
    case Work = 'work';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Mobile => 'Mobile',
            self::Home => 'Home',
            self::Work => 'Work',
            self::Other => 'Other',
        };
    }
}
