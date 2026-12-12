<?php

declare(strict_types=1);

namespace App\Services\Imports\Data;

/**
 * What a row says once its values are read: the values as the import will
 * use them, and a plain reason for each one that could not be read.
 */
final readonly class ParsedRow
{
    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $issues
     */
    public function __construct(
        public array $values,
        public array $issues = [],
    ) {}

    public function hasIssues(): bool
    {
        return $this->issues !== [];
    }
}
