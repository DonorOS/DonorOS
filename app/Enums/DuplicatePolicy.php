<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * What an import does with a row that matches a record already on file.
 */
enum DuplicatePolicy: string implements HasDescription, HasLabel
{
    case Skip = 'skip';
    case UpdateBlanks = 'update_blanks';
    case CreateNew = 'create_new';

    public function getLabel(): string
    {
        return match ($this) {
            self::Skip => 'Skip them',
            self::UpdateBlanks => 'Fill in what is blank',
            self::CreateNew => 'Create new records',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::Skip => 'Leave the records on file as they are.',
            self::UpdateBlanks => 'Add an email, phone, address, or name part where the record has none. Nothing on file is replaced.',
            self::CreateNew => 'Import every row as a new record, beside the one it matches.',
        };
    }

    /**
     * The choices offered for a kind of import. A gift on file is never
     * changed, so there is nothing to fill in. A fund or campaign on file
     * is used as it is, so there is nothing to choose.
     *
     * @return list<self>
     */
    public static function for(ImportType $type): array
    {
        return match ($type) {
            ImportType::Constituents => self::cases(),
            ImportType::Gifts => [self::Skip, self::CreateNew],
            ImportType::Funds, ImportType::Campaigns, ImportType::Notes => [self::Skip],
        };
    }
}
