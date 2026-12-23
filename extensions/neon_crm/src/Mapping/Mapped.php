<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Mapping;

/**
 * What one record of Neon CRM becomes: rows by field key, and how many of
 * what it held were left out, by a few words that say what each is.
 */
final readonly class Mapped
{
    /**
     * @param  list<array<string, string>>  $rows
     * @param  array<string, int>  $leftOut
     */
    public function __construct(
        public array $rows,
        public array $leftOut = [],
    ) {}
}
