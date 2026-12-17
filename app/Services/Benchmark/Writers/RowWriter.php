<?php

declare(strict_types=1);

namespace App\Services\Benchmark\Writers;

/**
 * Writes rows to a table as they are given, without a model or an event.
 * Only the benchmark seeder writes this way.
 */
interface RowWriter
{
    /**
     * @param  list<string>  $columns
     * @param  list<array<int, int|string|bool|null>>  $rows  Values in the order of the columns.
     */
    public function write(string $table, array $columns, array $rows): void;
}
