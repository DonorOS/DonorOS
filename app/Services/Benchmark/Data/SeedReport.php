<?php

declare(strict_types=1);

namespace App\Services\Benchmark\Data;

/**
 * What a seeding wrote, and what it took.
 */
final readonly class SeedReport
{
    /**
     * @param  array<string, int>  $rows  Rows written, by table.
     * @param  float  $writeSeconds  Generating and writing the rows, posting the gifts included.
     * @param  float  $vacuumSeconds  `VACUUM ANALYZE` (`ANALYZE` on SQLite) afterwards.
     * @param  int|null  $databaseBytes  The database's size afterwards, on PostgreSQL.
     * @param  int|null  $walBytes  Write-ahead log written while seeding, on PostgreSQL.
     */
    public function __construct(
        public array $rows,
        public float $writeSeconds,
        public float $vacuumSeconds,
        public ?int $databaseBytes,
        public ?int $walBytes,
    ) {}
}
