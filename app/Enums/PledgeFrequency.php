<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum PledgeFrequency: string implements HasLabel
{
    case OneTime = 'one_time';
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case Annual = 'annual';
    case Irregular = 'irregular';

    public function getLabel(): string
    {
        return match ($this) {
            self::OneTime => 'One time',
            self::Monthly => 'Monthly',
            self::Quarterly => 'Quarterly',
            self::Annual => 'Annual',
            self::Irregular => 'Irregular',
        };
    }
}
