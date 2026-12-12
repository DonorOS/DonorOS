<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum PaymentMethod: string implements HasLabel
{
    case Card = 'card';
    case Ach = 'ach';
    case Check = 'check';
    case Cash = 'cash';
    case Daf = 'daf';
    case Stock = 'stock';
    case InKind = 'in_kind';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Card => 'Card',
            self::Ach => 'ACH',
            self::Check => 'Check',
            self::Cash => 'Cash',
            self::Daf => 'Donor-advised fund',
            self::Stock => 'Stock',
            self::InKind => 'In kind',
            self::Other => 'Other',
        };
    }

    /**
     * A non-cash gift is described on a receipt, and its value is not stated.
     */
    public function isNonCash(): bool
    {
        return $this === self::Stock || $this === self::InKind;
    }

    /**
     * The values of the non-cash methods, for use in queries.
     *
     * @return list<string>
     */
    public static function nonCashValues(): array
    {
        return [self::Stock->value, self::InKind->value];
    }
}
