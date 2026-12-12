<?php

declare(strict_types=1);

namespace App\Services\Imports\Data;

/**
 * A CSV file as it was read: its header, and each row that has anything in
 * it, under the number a spreadsheet shows for that row.
 */
final readonly class CsvFile
{
    /**
     * @param  list<string>  $headers
     * @param  array<int, list<string>>  $rows  The cells of each row, by row number. The header is row 1.
     */
    public function __construct(
        public array $headers,
        public array $rows,
    ) {}
}
