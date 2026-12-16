<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a constituent's match key is made from (RFC 001, section 1).
 */
enum MatchKeyKind: string
{
    case Email = 'email';
    case Phone = 'phone';
    case EmailName = 'email_name';
    case PhoneName = 'phone_name';
    case NamePostal = 'name_postal';
    case NameStreet = 'name_street';
    case Phonetic = 'phonetic';

    /**
     * Why two constituents who share a key of this kind may be one.
     */
    public function reason(): string
    {
        return match ($this) {
            self::Email => 'Same email address',
            self::Phone => 'Same phone number',
            self::EmailName => 'Same name and email address',
            self::PhoneName => 'Same name and phone number',
            self::NamePostal => 'Same name and postal code',
            self::NameStreet => 'Same name and street address',
            self::Phonetic => 'Similar name and the same postal code',
        };
    }
}
