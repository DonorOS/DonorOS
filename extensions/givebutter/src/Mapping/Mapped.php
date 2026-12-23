<?php

declare(strict_types=1);

namespace DonorOS\Givebutter\Mapping;

/**
 * What one Givebutter record becomes: rows by field key, and how many of
 * what it held were left out, by a few words that say what each is.
 */
final readonly class Mapped
{
    /**
     * @param  list<array<string, string>>  $rows
     * @param  array<string, int>  $leftOut
     */
    public function __construct(
        public array $rows = [],
        public array $leftOut = [],
    ) {}

    public static function leftOut(string $what): self
    {
        return new self([], [$what => 1]);
    }
}
