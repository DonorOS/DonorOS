<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What the other person of a connection is to the one who is on show. A
 * connection is stored once and read from both sides: on a parent's profile
 * the other is a child, and on the child's a parent.
 */
enum ConnectionRole: string implements HasLabel
{
    case Parent = 'parent';
    case Child = 'child';
    case Sibling = 'sibling';
    case Family = 'family';
    case Friend = 'friend';
    case Introducer = 'introducer';
    case Introduced = 'introduced';

    /**
     * @param  bool  $otherIsFrom  Whether the other person is the one the connection starts from.
     */
    public static function of(ConnectionType $type, bool $otherIsFrom): self
    {
        return match ($type) {
            ConnectionType::ParentChild => $otherIsFrom ? self::Parent : self::Child,
            ConnectionType::Introduction => $otherIsFrom ? self::Introducer : self::Introduced,
            ConnectionType::Sibling => self::Sibling,
            ConnectionType::Family => self::Family,
            ConnectionType::Friend => self::Friend,
        };
    }

    public function type(): ConnectionType
    {
        return match ($this) {
            self::Parent, self::Child => ConnectionType::ParentChild,
            self::Introducer, self::Introduced => ConnectionType::Introduction,
            self::Sibling => ConnectionType::Sibling,
            self::Family => ConnectionType::Family,
            self::Friend => ConnectionType::Friend,
        };
    }

    /**
     * Whether a connection in this role starts from the other person.
     */
    public function otherIsFrom(): bool
    {
        return $this === self::Parent || $this === self::Introducer;
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Parent => 'Parent',
            self::Child => 'Child',
            self::Sibling => 'Sibling',
            self::Family => 'Other family',
            self::Friend => 'Friend',
            self::Introducer => 'Introduced this person',
            self::Introduced => 'Introduced by this person',
        };
    }
}
