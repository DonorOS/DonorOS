<?php

declare(strict_types=1);

namespace App\Services\Benchmark\Writers;

use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use LogicException;
use Pdo\Pgsql;
use RuntimeException;

/**
 * Writes rows with PostgreSQL's COPY, the fastest way in. Constraints and
 * triggers apply to each row as they do to an insert.
 */
final readonly class PostgresCopyWriter implements RowWriter
{
    public function __construct(
        private Connection $connection,
    ) {}

    public function write(string $table, array $columns, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $pdo = $this->connection instanceof PostgresConnection ? $this->connection->getPdo() : null;

        if (! $pdo instanceof Pgsql) {
            throw new LogicException('COPY needs a PostgreSQL connection.');
        }

        $lines = array_map(fn (array $row): string => implode("\t", array_map($this->field(...), $row)), $rows);

        if (! $pdo->copyFromArray($table, $lines, "\t", '\\\\N', implode(',', $columns))) {
            throw new RuntimeException("PostgreSQL did not take the rows for [{$table}].");
        }
    }

    /**
     * A value in COPY's text format: null as \N, booleans as t and f, and
     * a backslash, tab, or line break escaped.
     */
    private function field(int|string|bool|null $value): string
    {
        return match (true) {
            $value === null => '\N',
            $value === true => 't',
            $value === false => 'f',
            is_int($value) => (string) $value,
            default => strtr($value, ['\\' => '\\\\', "\t" => '\t', "\n" => '\n', "\r" => '\r']),
        };
    }
}
