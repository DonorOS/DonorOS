<?php

declare(strict_types=1);

namespace App\Services\Benchmark\Data;

use Closure;

/**
 * One thing the benchmark measures: a page as a person opens it, or the
 * work behind part of one.
 */
final readonly class BenchmarkScenario
{
    /**
     * @param  string  $name  Short and stable, as `docs/performance.md` names it.
     * @param  string  $description  What a person would be doing.
     * @param  Closure(): mixed  $run  The work. What it returns is set aside.
     */
    public function __construct(
        public string $name,
        public string $description,
        public Closure $run,
    ) {}
}
