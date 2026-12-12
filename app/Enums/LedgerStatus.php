<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where a ledger entry stands, as shown to a user. A gift is stored only as
 * a draft or posted: whether it has been reversed is read from the reversals
 * recorded against it.
 */
enum LedgerStatus: string implements HasColor, HasLabel
{
    case Draft = 'draft';
    case Posted = 'posted';
    case PartlyReversed = 'partly_reversed';
    case Reversed = 'reversed';
    case Reversal = 'reversal';

    public function getLabel(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Posted => 'Posted',
            self::PartlyReversed => 'Partly reversed',
            self::Reversed => 'Reversed',
            self::Reversal => 'Reversal',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Posted => 'success',
            self::PartlyReversed, self::Reversal => 'warning',
            self::Reversed => 'danger',
        };
    }
}
