<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * How strongly what two constituents share says they are one (RFC 001,
 * section 1). It is worked out from their match keys, and stored nowhere.
 */
enum DuplicateConfidence: string implements HasLabel
{
    case Likely = 'likely';
    case Possible = 'possible';

    public function getLabel(): string
    {
        return match ($this) {
            self::Likely => 'Likely',
            self::Possible => 'Possible',
        };
    }

    /**
     * What the pairs of this confidence share, in a sentence.
     */
    public function description(): string
    {
        return match ($this) {
            self::Likely => 'The same name with the same email address, phone number, or street address.',
            self::Possible => 'The same name in one postal code, or a similar name there, an email address, or a phone number shared between households.',
        };
    }

    /**
     * The kinds of key that make a pair likely on their own.
     *
     * @return list<MatchKeyKind>
     */
    public static function likelyKinds(): array
    {
        return [MatchKeyKind::EmailName, MatchKeyKind::PhoneName, MatchKeyKind::NameStreet];
    }
}
