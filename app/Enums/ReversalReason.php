<?php

declare(strict_types=1);

namespace App\Enums;

enum ReversalReason: string
{
    case EntryError = 'entry_error';
    case Refund = 'refund';
    case ReturnedPayment = 'returned_payment';
    case Chargeback = 'chargeback';
}
