<?php

declare(strict_types=1);

namespace DonorOS\Virtuous\Mapping;

/**
 * What one Virtuous record becomes: rows by field key, or nothing, with a
 * few words that say what it is when it is left out.
 */
final readonly class Mapped
{
    /**
     * @param  list<array<string, string>>  $rows
     */
    public function __construct(
        public array $rows,
        public ?string $leftOut = null,
    ) {}

    public static function leftOut(string $what): self
    {
        return new self([], $what);
    }
}
