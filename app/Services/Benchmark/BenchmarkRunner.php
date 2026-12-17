<?php

declare(strict_types=1);

namespace App\Services\Benchmark;

use App\Services\Benchmark\Data\BenchmarkScenario;
use App\Services\Benchmark\Data\ScenarioResult;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Times a scenario: once to warm up, then as many times as asked, counting
 * the queries of each run and keeping the slowest. On PostgreSQL it can
 * show how the slowest were carried out, with `EXPLAIN (ANALYZE, BUFFERS)`.
 */
final class BenchmarkRunner
{
    /**
     * How many of a run's slowest queries are kept.
     */
    private const int SLOWEST = 3;

    /**
     * @var list<array{sql: string, bindings: array<int, mixed>, ms: float}>
     */
    private array $queries = [];

    private bool $listening = false;

    private bool $capturing = false;

    public function __construct(
        private readonly Connection $connection,
    ) {}

    /**
     * Measure a scenario. One that fails, such as by running past the time
     * the database allows a query, is reported with the reason, so that
     * the scenarios after it are still measured.
     */
    public function measure(BenchmarkScenario $scenario, int $runs, bool $explain): ScenarioResult
    {
        $this->listen();
        $durations = [];

        try {
            ($scenario->run)();

            for ($i = 0; $i < max(1, $runs); $i++) {
                $this->queries = [];
                $this->capturing = true;
                $started = hrtime(true);

                ($scenario->run)();

                $durations[] = (hrtime(true) - $started) / 1e6;
                $this->capturing = false;
            }
        } catch (Throwable $exception) {
            $this->capturing = false;

            return new ScenarioResult($scenario->name, $scenario->description, count($durations), 0.0, 0.0, 0, 0.0, [], Str::limit($exception->getMessage(), 300));
        }

        sort($durations);
        $queries = $this->queries;
        usort($queries, fn (array $a, array $b): int => $b['ms'] <=> $a['ms']);

        return new ScenarioResult(
            name: $scenario->name,
            description: $scenario->description,
            runs: count($durations),
            medianMs: $this->percentile($durations, 50),
            p95Ms: $this->percentile($durations, 95),
            queries: count($queries),
            queryMs: array_sum(array_column($queries, 'ms')),
            slowest: array_map(fn (array $query): array => [
                'sql' => $query['sql'],
                'ms' => $query['ms'],
                'plan' => $explain ? $this->plan($query['sql'], $query['bindings']) : null,
            ], array_slice($queries, 0, self::SLOWEST)),
        );
    }

    private function listen(): void
    {
        if ($this->listening) {
            return;
        }

        $this->connection->listen(function (QueryExecuted $query): void {
            if ($this->capturing) {
                $this->queries[] = ['sql' => $query->sql, 'bindings' => array_values($query->bindings), 'ms' => $query->time ?? 0.0];
            }
        });

        $this->listening = true;
    }

    /**
     * How PostgreSQL carried the query out, when it is a read.
     *
     * @param  array<int, mixed>  $bindings
     */
    private function plan(string $sql, array $bindings): ?string
    {
        if ($this->connection->getDriverName() !== 'pgsql' || preg_match('/^\s*(select|with)\b/i', $sql) !== 1) {
            return null;
        }

        try {
            $rows = $this->connection->select('explain (analyze, buffers) '.$sql, $bindings);
        } catch (QueryException $exception) {
            return 'Not shown: '.Str::limit($exception->getMessage(), 200);
        }

        return implode("\n", array_map(fn (object $row): string => (string) (((array) $row)['QUERY PLAN'] ?? ''), $rows));
    }

    /**
     * @param  non-empty-list<float>  $sorted
     */
    private function percentile(array $sorted, int $percent): float
    {
        return $sorted[max(0, (int) ceil(count($sorted) * $percent / 100) - 1)];
    }
}
