<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum ReceiptType: string implements HasLabel
{
    case SingleGift = 'single_gift';
    case AnnualStatement = 'annual_statement';

    public function getLabel(): string
    {
        return match ($this) {
            self::SingleGift => 'Gift receipt',
            self::AnnualStatement => 'Annual statement',
        };
    }
}
