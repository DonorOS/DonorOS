<?php

declare(strict_types=1);

namespace App\Services\Benchmark;

use App\Models\Constituent;
use App\Models\Gift;
use App\Services\Demo\DemoMode;
use Illuminate\Contracts\Foundation\Application;

/**
 * Where the benchmark may run. It signs in as staff, so it never runs in
 * production or on a public demo, and it seeds only a database that holds
 * no constituent and no gift, so that it can never mix made-up records with
 * an organization's own.
 */
final readonly class BenchmarkGuard
{
    public function __construct(
        private Application $app,
        private DemoMode $demo,
    ) {}

    /**
     * Why the benchmark may not run here, or null when it may.
     */
    public function refusalToRun(): ?string
    {
        return match (true) {
            $this->app->isProduction() => 'The benchmark does not run in production. Run it on a copy of DonorOS whose APP_ENV is not production.',
            $this->demo->isEnabled() => 'The benchmark does not run on a public demo.',
            default => null,
        };
    }

    /**
     * Why benchmark data may not be seeded here, or null when it may.
     */
    public function refusalToSeed(): ?string
    {
        return $this->refusalToRun() ?? match (true) {
            Constituent::query()->exists() => 'This database already holds constituents. Benchmark data is seeded only into a database with no constituents and no gifts.',
            Gift::query()->exists() => 'This database already holds gifts. Benchmark data is seeded only into a database with no constituents and no gifts.',
            default => null,
        };
    }
}
