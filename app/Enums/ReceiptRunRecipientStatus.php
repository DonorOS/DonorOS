<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What became of one recipient of a bulk run of receipts.
 */
enum ReceiptRunRecipientStatus: string
{
    case Pending = 'pending';
    case Issued = 'issued';
    case Held = 'held';
    case Failed = 'failed';
    case Skipped = 'skipped';
}
