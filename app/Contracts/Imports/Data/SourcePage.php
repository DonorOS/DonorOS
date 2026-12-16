<?php

declare(strict_types=1);

namespace App\Contracts\Imports\Data;

/**
 * Some of a source's records of one kind, and where to carry on from.
 */
final readonly class SourcePage
{
    /**
     * @param  list<array<string, mixed>>  $rows  Each record as text by field key. An amount is text such as `1250.00`, never a float, and a date is written `2024-03-15`. A whole number is taken as its digits. A value the source does not have is left out, blank, or null. A value of any other kind stops the run.
     * @param  array<string, mixed>|null  $next  The cursor to ask for the next page with: plain values that only the source reads, and no secret. Null on the last page.
     * @param  int|null  $total  How many records of this kind there are in all, when the system says.
     */
    public function __construct(
        public array $rows,
        public ?array $next = null,
        public ?int $total = null,
    ) {}
}
