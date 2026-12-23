<?php

declare(strict_types=1);

namespace DonorOS\DonorPerfect\Reading;

use DonorOS\DonorPerfect\Mapping\Record;

/**
 * Some of a table's records, in order of their IDs, and where to carry on
 * from. There is no next page after the last.
 */
final readonly class Page
{
    /**
     * @param  list<Record>  $records
     * @param  array<string, mixed>|null  $next
     * @param  int|null  $total  How many records the table holds, on the first page.
     * @param  int  $unnumbered  How many lines of a file have no ID, on the first page.
     */
    public function __construct(
        public array $records,
        public ?array $next = null,
        public ?int $total = null,
        public int $unnumbered = 0,
    ) {}
}
