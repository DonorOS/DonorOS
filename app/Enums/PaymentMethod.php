<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentMethod: string
{
    case Card = 'card';
    case Ach = 'ach';
    case Check = 'check';
    case Cash = 'cash';
    case Daf = 'daf';
    case Stock = 'stock';
    case InKind = 'in_kind';
    case Other = 'other';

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
