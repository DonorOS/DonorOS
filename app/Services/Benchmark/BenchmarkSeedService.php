<?php

declare(strict_types=1);

namespace App\Services\Benchmark;

use App\Actions\Campaigns\Data\CampaignData;
use App\Actions\Campaigns\ManageCampaignsAction;
use App\Actions\Constituents\BuildMatchKeysAction;
use App\Actions\Funds\Data\FundData;
use App\Actions\Funds\ManageFundsAction;
use App\Actions\Setup\CompleteSetupAction;
use App\Actions\Setup\Data\SetupData;
use App\Enums\FundRestriction;
use App\Enums\UserRole;
use App\Models\Campaign;
use App\Models\Fund;
use App\Models\User;
use App\Services\Benchmark\Data\SeedContext;
use App\Services\Benchmark\Data\SeedPlan;
use App\Services\Benchmark\Data\SeedReport;
use App\Services\Benchmark\Writers\ChunkedInsertWriter;
use App\Services\Benchmark\Writers\PostgresCopyWriter;
use App\Services\Benchmark\Writers\RowWriter;
use App\Services\Constituents\ConstituentNameService;
use App\Services\Constituents\MatchKeyService;
use App\Services\Households\HouseholdNamingService;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Receipts\NumberSequenceService;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Seeds a synthetic nonprofit for the benchmark (`docs/performance.md`).
 *
 * This is the one place DonorOS writes records without its actions. A
 * million constituents and ten million gifts through the actions would take
 * days, and each gift would raise `GiftPosted` for every listener to act
 * on. The rows are what the actions would have written, and the ledger's
 * own constraints and triggers check them on PostgreSQL. What a person sets
 * up, the organization, its staff, funds, and campaigns, goes through the
 * actions as it does for anyone.
 */
final readonly class BenchmarkSeedService
{
    public function __construct(
        private Connection $connection,
        private CompleteSetupAction $setup,
        private ManageFundsAction $funds,
        private ManageCampaignsAction $campaigns,
        private BuildMatchKeysAction $matchKeys,
        private OrganizationSettingsService $settings,
        private MatchKeyService $keys,
        private ConstituentNameService $names,
        private HouseholdNamingService $households,
    ) {}

    /**
     * Seed the plan. Call `BenchmarkGuard::refusalToSeed()` first.
     *
     * @param  (Closure(int, int): void)|null  $progress  Told the constituents and gifts of each chunk as it is written.
     *
     * @throws InvalidArgumentException Before anything is written, when the plan asks for fewer gifts than its donors give at the least.
     */
    public function seed(SeedPlan $plan, ?Closure $progress = null): SeedReport
    {
        $population = new SyntheticPopulation($plan);
        $population->giftCounts();

        $wal = $this->walPosition();
        $started = hrtime(true);

        $staff = $this->staff();
        $context = $this->context($plan, $staff);
        $loader = new LedgerLoader($this->connection, $this->writer(), $staff[0]);
        $written = array_fill_keys(array_keys(SyntheticNonprofit::COLUMNS), 0);

        $nonprofit = new SyntheticNonprofit($plan, $population, $context, $this->keys, $this->names, $this->households);

        foreach ($nonprofit->chunks() as $rows) {
            $loader->load($rows);

            foreach ($rows as $table => $tableRows) {
                $written[$table] += count($tableRows);
            }

            if ($progress !== null) {
                $progress(count($rows['constituents']), count($rows['gifts']));
            }
        }

        $this->finish();
        $writeSeconds = (hrtime(true) - $started) / 1e9;

        $started = hrtime(true);
        $this->vacuum();
        $vacuumSeconds = (hrtime(true) - $started) / 1e9;

        return new SeedReport(
            rows: $written,
            writeSeconds: $writeSeconds,
            vacuumSeconds: $vacuumSeconds,
            databaseBytes: $this->isPostgres() ? (int) $this->connection->scalar('select pg_database_size(current_database())') : null,
            walBytes: $wal === null ? null : (int) $this->connection->scalar('select pg_wal_lsn_diff(pg_current_wal_lsn(), ?)', [$wal]),
        );
    }

    /**
     * The active staff, an admin first. An installation that is not yet set
     * up is set up as a benchmark organization, with an admin whose password
     * nobody is told: `php artisan donoros:admin` makes one to sign in with.
     *
     * @return non-empty-list<int>
     */
    private function staff(): array
    {
        if (! User::query()->exists()) {
            $this->setup->handle(new SetupData(
                name: 'Benchmark Admin',
                email: 'benchmark-admin@example.org',
                password: Str::password(40),
                organizationName: 'Benchmark Nonprofit',
                fiscalYearStartMonth: 7,
                annualGoalCents: 250_000_000,
            ));
        }

        $staff = [];

        foreach (User::query()->ableToSignIn()->orderByRaw('case when role = ? then 0 else 1 end', [UserRole::Admin->value])->orderBy('id')->pluck('id') as $id) {
            $staff[] = (int) $id;
        }

        if ($staff === []) {
            throw new RuntimeException('No one on the team is active. Make an admin with php artisan donoros:admin first.');
        }

        return $staff;
    }

    /**
     * @param  non-empty-list<int>  $staff
     */
    private function context(SeedPlan $plan, array $staff): SeedContext
    {
        $defaultFundId = $this->settings->current()->default_fund_id ?? $this->fund('General Operating Fund', null, FundRestriction::Unrestricted);

        $otherFunds = [];

        foreach (SyntheticVocabulary::FUNDS as [$name, $code, $restriction]) {
            $otherFunds[] = $this->fund($name, $code, FundRestriction::from($restriction));
        }

        $campaigns = [];

        for ($year = $plan->asOf->year - $plan->years; $year <= $plan->asOf->year; $year++) {
            $annual = $this->campaign("Annual Appeal {$year}", "BM-AA{$year}", null, "{$year}-01-01", "{$year}-12-31", null);
            $campaigns[$year] = [
                $annual->id,
                $this->campaign("Spring Gala {$year}", "BM-GALA{$year}", null, "{$year}-04-01", "{$year}-05-31", 15_000_000)->id,
                $this->campaign("Giving Tuesday {$year}", "BM-GT{$year}", $annual, "{$year}-11-15", "{$year}-12-05", null)->id,
                $this->campaign("Year-End Appeal {$year}", "BM-YE{$year}", $annual, "{$year}-11-01", "{$year}-12-31", null)->id,
            ];
        }

        $firstIds = [];

        foreach (SyntheticNonprofit::TABLES_WITH_IDS as $table) {
            $firstIds[$table] = (int) $this->connection->table($table)->max('id') + 1;
        }

        $nextNumber = (int) $this->connection->table('number_sequences')->where('name', NumberSequenceService::RECEIPT)->value('next_value');

        return new SeedContext(
            firstIds: $firstIds,
            userIds: $staff,
            defaultFundId: $defaultFundId,
            otherFundIds: array_values(array_diff($otherFunds, [$defaultFundId])),
            campaignsByYear: $campaigns,
            currency: $this->settings->currency(),
            firstReceiptNumber: max($nextNumber, (int) $this->connection->table('receipts')->max('receipt_number') + 1),
        );
    }

    /**
     * The fund of that code or name, made through the action if there is none.
     */
    private function fund(string $name, ?string $code, FundRestriction $restriction): int
    {
        $fund = Fund::query()
            ->where(fn ($query) => $query->whereRaw('lower(name) = ?', [mb_strtolower($name)])
                ->when($code !== null, fn ($query) => $query->orWhereRaw('lower(code) = ?', [mb_strtolower((string) $code)])))
            ->first();

        return ($fund ?? $this->funds->create(new FundData($name, $code, restriction: $restriction)))->id;
    }

    /**
     * The campaign of that code, made through the action if there is none.
     */
    private function campaign(string $name, string $code, ?Campaign $parent, string $startsOn, string $endsOn, ?int $goalCents): Campaign
    {
        return Campaign::query()->whereRaw('lower(code) = ?', [mb_strtolower($code)])->first()
            ?? $this->campaigns->create(new CampaignData($name, $code, $parent, $startsOn, $endsOn, $goalCents));
    }

    /**
     * Leave the database as the actions would have: each id sequence past
     * the rows written, the next receipt number free, and the match keys
     * known to be built.
     */
    private function finish(): void
    {
        if ($this->isPostgres()) {
            foreach (SyntheticNonprofit::TABLES_WITH_IDS as $table) {
                $this->connection->statement("select setval(pg_get_serial_sequence('{$table}', 'id'), max(id)) from {$table} having max(id) is not null");
            }
        }

        $this->connection->table('number_sequences')->updateOrInsert(
            ['name' => NumberSequenceService::RECEIPT],
            ['next_value' => (int) $this->connection->table('receipts')->max('receipt_number') + 1],
        );

        if (! $this->keys->isBuilt()) {
            $this->matchKeys->markBuilt();
        }
    }

    /**
     * Fresh statistics, so that query plans are made for the data as it is.
     * PostgreSQL also marks the new rows visible to every transaction, as a
     * database long in use has them, so that an index answers alone. It
     * cannot vacuum inside a transaction, as a test runs, and then only
     * analyzes.
     *
     * Each table is vacuumed by one process. Vacuuming a large table's
     * indexes side by side asks for shared memory the size of
     * `maintenance_work_mem`, which is as much as a container gives
     * PostgreSQL unless it is told otherwise, and the vacuum then fails.
     */
    private function vacuum(): void
    {
        if (! $this->isPostgres()) {
            $this->connection->statement('analyze');

            return;
        }

        $command = $this->connection->transactionLevel() > 0 ? 'analyze' : 'vacuum (analyze, parallel 0)';

        foreach (array_keys(SyntheticNonprofit::COLUMNS) as $table) {
            $this->connection->statement("{$command} {$table}");
        }
    }

    private function writer(): RowWriter
    {
        return $this->isPostgres() ? new PostgresCopyWriter($this->connection) : new ChunkedInsertWriter($this->connection);
    }

    /**
     * Where the write-ahead log stands, where it can be read.
     */
    private function walPosition(): ?string
    {
        if (! $this->isPostgres()) {
            return null;
        }

        try {
            return (string) $this->connection->scalar('select pg_current_wal_lsn()::text');
        } catch (Throwable) {
            return null;
        }
    }

    private function isPostgres(): bool
    {
        return $this->connection->getDriverName() === 'pgsql';
    }
}
