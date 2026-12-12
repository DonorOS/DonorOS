<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * What a CSV file brings in.
 */
enum ImportType: string implements HasDescription, HasLabel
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
    public function getDescription(): string
    {
        return match ($this) {
            self::Constituents => 'People and organizations, with their email, phone, address, and what they have asked not to be sent.',
            self::Gifts => 'Past gifts from constituents already on file, found by their legacy ID or email address.',
        };
    }

    public function noun(int $count = 1): string
    {
        return match ($this) {
            self::Constituents => $count === 1 ? 'constituent' : 'constituents',
            self::Gifts => $count === 1 ? 'gift' : 'gifts',
        };
    }
}
