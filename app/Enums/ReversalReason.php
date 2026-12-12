<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum ReversalReason: string implements HasLabel
{
    case EntryError = 'entry_error';
    case Refund = 'refund';
    case ReturnedPayment = 'returned_payment';
    case Chargeback = 'chargeback';

    public function getLabel(): string
    {
        return match ($this) {
            self::EntryError => 'Entry error',
            self::Refund => 'Refund',
            self::ReturnedPayment => 'Returned payment',
            self::Chargeback => 'Chargeback',
        };
    }
}
