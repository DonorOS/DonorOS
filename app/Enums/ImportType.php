<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What a CSV file brings in.
 */
enum ImportType: string implements HasLabel
{
    case Constituents = 'constituents';
    case Gifts = 'gifts';

    public function getLabel(): string
    {
        return match ($this) {
            self::Constituents => 'Constituents and households',
            self::Gifts => 'Historical gifts',
        };
    }

    /**
     * What one row of the file becomes.
     */
    public function noun(int $count = 1): string
    {
        return match ($this) {
            self::Constituents => $count === 1 ? 'constituent' : 'constituents',
            self::Gifts => $count === 1 ? 'gift' : 'gifts',
        };
    }
}
