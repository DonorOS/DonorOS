<?php

declare(strict_types=1);

namespace App\Services\Imports\Data;

/**
 * One thing an import can read from a column.
 */
final readonly class ImportField
{
    /**
     * @param  list<string>  $aliases  The headers this field is commonly given.
     */
    public function __construct(
        public string $key,
        public string $label,
        public array $aliases,
    ) {}
}
