<?php

declare(strict_types=1);

namespace App\Services\Imports\Data;

use App\Enums\ImportType;

/**
 * The row of an earlier run of a migration that holds a record a later
 * row names, and whether it passed its check.
 */
final readonly class SiblingRow
{
    public function __construct(
        public ImportType $type,
        public int $rowNumber,
        public bool $passed,
    ) {}
}
