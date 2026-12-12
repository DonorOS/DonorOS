<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * What the check found for a row, and then what the import did with it.
 */
enum ImportRowStatus: string implements HasColor, HasLabel
{
    case Pending = 'pending';
    case New = 'new';
    case Match = 'match';
    case Issue = 'issue';
    case Created = 'created';
    case Updated = 'updated';
    case Skipped = 'skipped';
    case Failed = 'failed';

    public function getLabel(): string
    {
        return match ($this) {
            self::Pending => 'Not checked',
            self::New => 'New',
            self::Match => 'Already on file',
            self::Issue => 'Needs attention',
            self::Created => 'Imported',
            self::Updated => 'Updated',
            self::Skipped => 'Skipped',
            self::Failed => 'Not imported',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pending, self::Skipped => 'gray',
            self::New, self::Created, self::Updated => 'success',
            self::Match => 'info',
            self::Issue => 'warning',
            self::Failed => 'danger',
        };
    }

    /**
     * Whether the row passed the check and waits to be imported.
     */
    /**
     * Whether the row has a record of its own to show: one it created, or
     * one it filled in.
     */
    public function isImported(): bool
    {
        return $this === self::Created || $this === self::Updated;
    }

    public function isImportable(): bool
    {
        return $this === self::New || $this === self::Match;
    }

    /**
     * Whether the row belongs in the file of rows to fix.
     */
    public function isError(): bool
    {
        return $this === self::Issue || $this === self::Failed;
    }

    /**
     * @return list<string>
     */
    public static function errorValues(): array
    {
        return [self::Issue->value, self::Failed->value];
    }

    /**
     * @return list<string>
     */
    public static function importableValues(): array
    {
        return [self::New->value, self::Match->value];
    }
}
