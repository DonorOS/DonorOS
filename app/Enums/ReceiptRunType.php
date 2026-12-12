<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What a bulk run of receipts covers.
 */
enum ReceiptRunType: string implements HasLabel
{
    case Batch = 'batch';
    case Unacknowledged = 'unacknowledged';
    case AnnualStatements = 'annual_statements';

    public function getLabel(): string
    {
        return match ($this) {
            self::Batch => 'Posted batch',
            self::Unacknowledged => 'Unacknowledged gifts',
            self::AnnualStatements => 'Year-end statements',
        };
    }
}
