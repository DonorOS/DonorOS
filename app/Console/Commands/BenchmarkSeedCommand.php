<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\BenchmarkPreset;
use App\Services\Benchmark\BenchmarkGuard;
use App\Services\Benchmark\BenchmarkSeedService;
use App\Services\Benchmark\Data\SeedPlan;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Seeds a synthetic nonprofit to measure DonorOS against, as
 * `docs/performance.md` describes. It runs only on a database with no
 * constituents and no gifts, never in production, and never on a demo.
 */
#[Signature('donoros:benchmark-seed
    {--preset= : small (10,000 constituents, 50,000 gifts), medium (100,000 and 1,000,000), or large (1,000,000 and 10,000,000)}
    {--constituents=10000 : People and organizations, about three in five of whom give}
    {--gifts=50000 : Gifts in the ledger. A few refunds are recorded beside them}
    {--years=8 : Years of giving, ending today}
    {--seed=2026 : The seed every random choice follows. The same seed on the same day seeds the same records}')]
#[Description('Seed a synthetic nonprofit into an empty database, to measure DonorOS at scale. Never in production')]
final class BenchmarkSeedCommand extends Command
{
    public function handle(BenchmarkGuard $guard, BenchmarkSeedService $seeder): int
    {
        $refusal = $guard->refusalToSeed();

        if ($refusal !== null) {
            $this->components->error($refusal.' Nothing was written.');

            return self::FAILURE;
        }

        try {
            $plan = $this->plan();
        } catch (InvalidArgumentException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Seeding %s constituents and %s gifts over %d years, from seed %d.',
            number_format($plan->constituents),
            number_format($plan->gifts),
            $plan->years,
            $plan->seed,
        ));

        $bar = $this->output->createProgressBar($plan->constituents);
        $bar->setFormat(' %current%/%max% constituents [%bar%] %percent:3s%% %elapsed:6s% · %message%');
        $bar->setMessage('0 gifts');
        $gifts = 0;

        try {
            $report = $seeder->seed($plan, function (int $constituents, int $written) use ($bar, &$gifts): void {
                $gifts += $written;
                $bar->setMessage(number_format($gifts).' ledger entries');
                $bar->advance($constituents);
            });
        } catch (InvalidArgumentException $exception) {
            $this->newLine(2);
            $this->components->error($exception->getMessage().' Nothing was written.');

            return self::FAILURE;
        }

        $bar->finish();
        $this->newLine(2);

        $this->table(['Table', 'Rows'], array_map(
            fn (string $table, int $rows): array => [$table, number_format($rows)],
            array_keys($report->rows),
            $report->rows,
        ));

        $this->components->twoColumnDetail('Writing, with every gift posted', sprintf('%.1f s', $report->writeSeconds));
        $this->components->twoColumnDetail('Fresh statistics (VACUUM ANALYZE)', sprintf('%.1f s', $report->vacuumSeconds));

        if ($report->databaseBytes !== null) {
            $this->components->twoColumnDetail('Database size', $this->bytes($report->databaseBytes));
        }

        if ($report->walBytes !== null) {
            $this->components->twoColumnDetail('Write-ahead log written', $this->bytes($report->walBytes));
        }

        $this->components->info('Seeded. Measure with php artisan donoros:benchmark-run.');

        return self::SUCCESS;
    }

    /**
     * @throws InvalidArgumentException
     */
    private function plan(): SeedPlan
    {
        $preset = $this->option('preset');

        if ($preset !== null) {
            $preset = BenchmarkPreset::tryFrom((string) $preset)
                ?? throw new InvalidArgumentException('Choose a preset of small, medium, or large.');
        }

        return new SeedPlan(
            constituents: $preset?->constituents() ?? $this->number('constituents'),
            gifts: $preset?->gifts() ?? $this->number('gifts'),
            years: $this->number('years'),
            seed: $this->number('seed'),
            asOf: CarbonImmutable::today(),
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    private function number(string $option): int
    {
        $value = $this->option($option);

        if (is_int($value) && $value >= 0) {
            return $value;
        }

        if (! is_string($value) || preg_match('/^\d{1,9}$/', str_replace(',', '', $value)) !== 1) {
            throw new InvalidArgumentException("Give --{$option} as a whole number.");
        }

        return (int) str_replace(',', '', $value);
    }

    private function bytes(int $bytes): string
    {
        return match (true) {
            $bytes >= 1024 ** 3 => sprintf('%.2f GB', $bytes / 1024 ** 3),
            $bytes >= 1024 ** 2 => sprintf('%.1f MB', $bytes / 1024 ** 2),
            default => sprintf('%d kB', intdiv($bytes, 1024)),
        };
    }
}
