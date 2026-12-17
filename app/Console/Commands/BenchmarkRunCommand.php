<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Benchmark\BenchmarkScenarios;
use App\Models\User;
use App\Services\Benchmark\BenchmarkGuard;
use App\Services\Benchmark\BenchmarkRunner;
use App\Services\Benchmark\Data\BenchmarkScenario;
use App\Services\Benchmark\Data\ScenarioResult;
use Filament\Facades\Filament;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Measures the pages people open most, and the work behind them, against
 * whatever the database holds: median and 95th percentile times, and the
 * queries each makes. See `docs/performance.md`.
 */
#[Signature('donoros:benchmark-run
    {scenarios?* : Scenarios to measure, such as home or view.*. All of them when none is named}
    {--runs=5 : Timed runs of each, after one to warm up}
    {--explain : Show how PostgreSQL carried out the slowest queries of each}
    {--timeout=0 : On PostgreSQL, the seconds a query may run before it is stopped and its scenario reported as failed. 0 for no limit}
    {--json= : Also write the results to this file, as JSON}
    {--list : List the scenarios and measure nothing}')]
#[Description('Measure how fast the workspace answers on the data this database holds. Never in production')]
final class BenchmarkRunCommand extends Command
{
    public function handle(BenchmarkGuard $guard, BenchmarkScenarios $catalog, BenchmarkRunner $runner, AuthFactory $auth, Connection $connection): int
    {
        $refusal = $guard->refusalToRun();

        if ($refusal !== null) {
            $this->components->error($refusal);

            return self::FAILURE;
        }

        $admin = User::query()->activeAdmins()->orderBy('id')->first();

        if ($admin === null) {
            $this->components->error('No admin can sign in. Make one with php artisan donoros:admin.');

            return self::FAILURE;
        }

        $auth->guard('web')->setUser($admin);
        Filament::setCurrentPanel(Filament::getPanel('app'));

        try {
            $scenarios = $this->chosen($catalog->all($admin));
        } catch (RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($this->option('list')) {
            $this->table(['Scenario', 'What it measures'], array_map(fn (BenchmarkScenario $scenario): array => [$scenario->name, $scenario->description], $scenarios));

            return self::SUCCESS;
        }

        $runs = max(1, (int) $this->option('runs'));
        $explain = (bool) $this->option('explain');
        $timeout = max(0, (int) $this->option('timeout'));
        $results = [];

        if ($timeout > 0 && $connection->getDriverName() === 'pgsql') {
            $connection->statement("set statement_timeout = '{$timeout}s'");
        }

        foreach ($scenarios as $scenario) {
            $result = $runner->measure($scenario, $runs, $explain);
            $results[] = $result;

            $this->components->twoColumnDetail(
                $result->name,
                $result->failure === null
                    ? sprintf('median %s · p95 %s · %d queries', $this->ms($result->medianMs), $this->ms($result->p95Ms), $result->queries)
                    : '<fg=red>failed</> '.$result->failure,
            );

            if ($explain) {
                $this->explain($result);
            }
        }

        $path = $this->option('json');

        if (is_string($path) && $path !== '') {
            file_put_contents($path, json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $this->components->info("Results written to {$path}.");
        }

        return array_filter($results, fn (ScenarioResult $result): bool => $result->failure !== null) === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * The scenarios named, each name a scenario or a prefix ending in *.
     *
     * @param  list<BenchmarkScenario>  $all
     * @return list<BenchmarkScenario>
     *
     * @throws RuntimeException When a name matches none.
     */
    private function chosen(array $all): array
    {
        $names = (array) $this->argument('scenarios');

        if ($names === []) {
            return $all;
        }

        $chosen = [];

        foreach ($names as $name) {
            $matches = array_filter($all, fn (BenchmarkScenario $scenario): bool => Str::is((string) $name, $scenario->name));

            if ($matches === []) {
                throw new RuntimeException("There is no scenario [{$name}]. List them with --list.");
            }

            $chosen = [...$chosen, ...array_values($matches)];
        }

        return $chosen;
    }

    private function explain(ScenarioResult $result): void
    {
        foreach ($result->slowest as $query) {
            if ($query['plan'] === null) {
                continue;
            }

            $this->line(sprintf('  <fg=gray>%s · %s</>', $this->ms($query['ms']), Str::limit($query['sql'], 160)));
            $this->line(preg_replace('/^/m', '    ', $query['plan']) ?? $query['plan']);
            $this->newLine();
        }
    }

    private function ms(float $ms): string
    {
        return $ms >= 1_000 ? sprintf('%.2f s', $ms / 1_000) : sprintf('%.1f ms', $ms);
    }
}
