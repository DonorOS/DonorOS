<?php

declare(strict_types=1);

namespace App\Services\Benchmark\Data;

/**
 * What measuring one scenario found.
 */
final readonly class ScenarioResult
{
    /**
     * @param  float  $medianMs  The middle of the timed runs.
     * @param  float  $p95Ms  The 95th percentile of the timed runs.
     * @param  int  $queries  Database queries in one run.
     * @param  float  $queryMs  Time spent in those queries, in one run.
     * @param  list<array{sql: string, ms: float, plan: string|null}>  $slowest  The slowest queries of one run, with their plans when asked for.
     * @param  string|null  $failure  Why the scenario could not be measured, such as a query that ran past the time allowed.
     */
    public function __construct(
        public string $name,
        public string $description,
        public int $runs,
        public float $medianMs,
        public float $p95Ms,
        public int $queries,
        public float $queryMs,
        public array $slowest,
        public ?string $failure = null,
    ) {}
}
