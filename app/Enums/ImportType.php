<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * What an import brings in. The cases are in the order a migration imports
 * them, so that a record is on file before the rows that name it.
 */
enum ImportType: string implements HasDescription, HasLabel
{
    case Funds = 'funds';
    case Campaigns = 'campaigns';
    case Constituents = 'constituents';
    case Gifts = 'gifts';

    public function getLabel(): string
    {
        return match ($this) {
            self::Funds => 'Funds',
            self::Campaigns => 'Campaigns and appeals',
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
            self::Funds => 'Where gifts go in your accounts, with each fund\'s code, GL code, and restriction.',
            self::Campaigns => 'The campaigns and appeals gifts were raised through, with their dates and goals.',
            self::Constituents => 'People and organizations, with their email, phone, address, and what they have asked not to be sent.',
            self::Gifts => 'Past gifts from constituents already on file, found by their legacy ID or email address.',
        };
    }

    public function noun(int $count = 1): string
    {
        return match ($this) {
            self::Funds => $count === 1 ? 'fund' : 'funds',
            self::Campaigns => $count === 1 ? 'campaign' : 'campaigns',
            self::Constituents => $count === 1 ? 'constituent' : 'constituents',
            self::Gifts => $count === 1 ? 'gift' : 'gifts',
        };
    }

    /**
     * The field of a row that holds the record's own legacy ID.
     */
    public function legacyIdField(): string
    {
        return $this === self::Gifts ? 'legacy_gift_id' : 'legacy_id';
    }

    /**
     * The kinds given, in the order they are imported.
     *
     * @param  array<array-key, self>  $types
     * @return list<self>
     */
    public static function inOrder(array $types): array
    {
        return array_values(array_filter(self::cases(), fn (self $type): bool => in_array($type, $types, true)));
    }
}
