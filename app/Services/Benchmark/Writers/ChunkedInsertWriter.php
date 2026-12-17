<?php

declare(strict_types=1);

namespace App\Services\Benchmark\Writers;

use Illuminate\Database\Connection;

/**
 * Writes rows with inserts of many rows each, for a database without COPY.
 */
final readonly class ChunkedInsertWriter implements RowWriter
{
    /**
     * How many values one insert binds at most.
     */
    private const int MOST_VALUES = 900;

    public function __construct(
        private Connection $connection,
    ) {}

    public function write(string $table, array $columns, array $rows): void
    {
        foreach (array_chunk($rows, max(1, intdiv(self::MOST_VALUES, count($columns)))) as $chunk) {
            $this->connection->table($table)->insert(array_map(fn (array $row): array => array_combine($columns, $row), $chunk));
        }
    }
}
