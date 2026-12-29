<?php

declare(strict_types=1);

namespace DonorOS\MatchingGifts\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where an employer's match stands. A match is open until it is received
 * or it is known not to be coming.
 */
enum MatchStatus: string implements HasColor, HasLabel
{
    /** The donor's employer matches gifts, and nothing has been sent yet. */
    case Expected = 'expected';

    /** The request is with the employer. */
    case Submitted = 'submitted';

    /** The employer's gift arrived and is in the ledger. */
    case Received = 'received';

    /** The employer will not match this gift. */
    case NotComing = 'not_coming';

    public function getLabel(): string
    {
        return match ($this) {
            self::Expected => 'Expected',
            self::Submitted => 'Submitted',
            self::Received => 'Received',
            self::NotComing => 'Not coming',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Expected => 'warning',
            self::Submitted => 'info',
            self::Received => 'success',
            self::NotComing => 'gray',
        };
    }

    public function isOpen(): bool
    {
        return in_array($this, self::open(), true);
    }

    /**
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::Expected, self::Submitted];
    }
}
