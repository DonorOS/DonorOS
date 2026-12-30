<?php

declare(strict_types=1);

namespace App\Console\Benchmark;

use App\Enums\ReceiptRunType;
use App\Enums\StewardshipCueType;
use App\Filament\Clusters\CampaignsAndFunds\Resources\Campaigns\CampaignResource;
use App\Filament\Clusters\CampaignsAndFunds\Resources\Funds\FundResource;
use App\Filament\Forms\ConstituentSelect;
use App\Filament\Pages\DataHealth;
use App\Filament\Pages\Duplicates;
use App\Filament\Pages\Home;
use App\Filament\Pages\Receipts;
use App\Filament\Pages\Reports\ActiveDonors;
use App\Filament\Pages\ViewsAndReports;
use App\Filament\Resources\Constituents\ConstituentResource;
use App\Filament\Resources\Gifts\GiftResource;
use App\Models\Affiliation;
use App\Models\Constituent;
use App\Models\ConstituentConnection;
use App\Models\EmailAddress;
use App\Models\Gift;
use App\Models\ReceiptRun;
use App\Models\User;
use App\Services\Benchmark\Data\BenchmarkScenario;
use App\Services\Benchmark\PageVisitor;
use App\Services\Dashboard\HomeDashboardService;
use App\Services\DataHealth\DataHealthService;
use App\Services\Giving\Data\Period;
use App\Services\Giving\RevenueService;
use App\Services\Mcp\LapsedDonorService;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Receipts\ReceiptPreflightService;
use App\Services\Receipts\ReceiptRunService;
use App\Services\Stewardship\StewardshipCuesService;
use App\Services\Stewardship\StewardshipQueueService;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * What `donoros:benchmark-run` measures: the pages people open most and
 * the work that grows with the data behind them, as `docs/performance.md`
 * lists it.
 */
final readonly class BenchmarkScenarios
{
    public function __construct(
        private PageVisitor $pages,
        private HomeDashboardService $dashboard,
        private StewardshipQueueService $queue,
        private StewardshipCuesService $cues,
        private DataHealthService $dataHealth,
        private LapsedDonorService $lapsed,
        private ReceiptPreflightService $preflight,
        private ReceiptRunService $receiptRuns,
        private RevenueService $revenue,
        private OrganizationSettingsService $settings,
        private Connection $connection,
    ) {}

    /**
     * Every scenario, as the user would see it.
     *
     * @return list<BenchmarkScenario>
     *
     * @throws RuntimeException When the database holds no gift to measure.
     */
    public function all(User $user): array
    {
        $page = fn (string $name, string $description, string $url): BenchmarkScenario => new BenchmarkScenario(
            $name,
            $description,
            fn () => $this->pages->open($url, $user),
        );

        $heaviest = Gift::query()->toBase()->select('donor_id')->groupBy('donor_id')->orderByRaw('count(*) desc')->orderBy('donor_id')->value('donor_id')
            ?? throw new RuntimeException('There are no gifts to measure. Seed some with php artisan donoros:benchmark-seed.');
        $surname = Constituent::query()->whereNotNull('last_name')->orderByDesc('id')->value('last_name') ?? 'Smith';
        $rare = Str::before((string) EmailAddress::query()->orderByDesc('id')->value('email'), '@');
        $lastYear = CarbonImmutable::today()->year - 1;
        $statements = new ReceiptRun(['type' => ReceiptRunType::AnnualStatements, 'tax_year' => $lastYear]);
        $common = Constituent::query()->toBase()->whereNotNull('last_name')->select('last_name')->groupBy('last_name')->orderByRaw('count(*) desc')->orderBy('last_name')->value('last_name') ?? 'Smith';
        $short = Str::substr($common, 0, 3);
        $shorter = Str::substr($common, 0, 2);
        $search = Filament::getGlobalSearchProvider() ?? throw new RuntimeException('The workspace has no search in its top bar.');

        $scenarios = [
            $page('home', 'Home, as an admin opens it, drawn before its figures, cues, and checks arrive', Home::getUrl()),
            new BenchmarkScenario('home.figures', "Home's figures: raised, retention, sustainers, unacknowledged gifts", fn () => $this->dashboard->kpis()),
            new BenchmarkScenario('home.queue', 'The stewardship queue', fn () => $this->queue->items()),
            new BenchmarkScenario('home.cues', 'The four stewardship cues, counted', fn () => $this->cues->cues()),
            new BenchmarkScenario('home.data-health', 'The data health checks, counted', fn () => $this->dataHealth->summary()),
        ];

        foreach (StewardshipCueType::cases() as $type) {
            $scenarios[] = new BenchmarkScenario("cue.{$type->value}", "One cue counted: {$type->value}", fn () => $this->cues->find($type->value));
        }

        foreach ($this->dataHealth->checks() as $check) {
            $scenarios[] = new BenchmarkScenario("check.{$check->key()}", "One check counted: {$check->label()}", fn () => $check->count());
        }

        $scenarios = [
            ...$scenarios,
            $page('people', 'People & Households, by name', ConstituentResource::getUrl('index')),
            $page('people.by-giving', 'People & Households, by lifetime giving', ConstituentResource::getUrl('index', ['sort' => 'lifetime_cents:desc'])),
            $page('people.search', "People & Households, searched for [{$surname}]", ConstituentResource::getUrl('index', ['search' => $surname])),
            $page('gifts', 'The gift ledger', GiftResource::getUrl('index')),
            $page('gifts.by-method', 'The gift ledger, gifts of stock only', GiftResource::getUrl('index', ['filters' => ['payment_method' => ['value' => 'stock']]])),
            $page('gifts.unacknowledged', 'The gift ledger, unacknowledged gifts only', GiftResource::getUrl('index', ['filters' => ['acknowledgment' => ['value' => 'unacknowledged']]])),
            $page('views', 'Views & Reports, drawn before its counts arrive', ViewsAndReports::getUrl()),
        ];

        foreach (ViewsAndReports::VIEWS as $view) {
            $label = $view::getNavigationLabel();
            $label = $label instanceof Htmlable ? strip_tags($label->toHtml()) : $label;
            $key = Str::after($view::getSlug(), 'reports/');

            $scenarios[] = new BenchmarkScenario("count.{$key}", "The count on the card of {$label}, under Views & Reports", fn () => $view::count());
            $scenarios[] = $page("view.{$key}", "The pinned view {$label}", $view::getUrl());
        }

        return [
            ...$scenarios,
            $page('profile', 'The profile of the donor with the most gifts', ConstituentResource::getUrl('view', ['record' => $heaviest])),
            ...$this->ties($page),
            $page('duplicates', 'Duplicates, likely pairs', Duplicates::getUrl()),
            $page('data-health', 'Data Health, drawn before its checks are counted', DataHealth::getUrl()),
            $page('receipts', 'The Receipts tab, drawn before what is waiting is counted', Receipts::getUrl()),
            new BenchmarkScenario('receipts.waiting', 'What is waiting for a receipt: gifts, and posted batches', fn () => [
                $this->receiptRuns->unacknowledgedCount(),
                $this->receiptRuns->batchesAwaitingReceipts(),
            ]),
            new BenchmarkScenario('search.global', 'Search in the top bar for one email address', fn () => $search->getResults($rare)),
            new BenchmarkScenario('search.name', "Search in the top bar for the most common surname, [{$common}]", fn () => $search->getResults($common)),
            new BenchmarkScenario('search.short', "Search in the top bar for three letters, [{$short}]", fn () => $search->getResults($short)),
            new BenchmarkScenario('search.two-letters', "Search in the top bar for two letters, [{$shorter}]", fn () => $search->getResults($shorter)),
            new BenchmarkScenario('picker.two-letters', "The donor picker, searched for two letters, [{$shorter}]", fn () => ConstituentSelect::make('donor_id')->getSearchResults($shorter)),
            new BenchmarkScenario('picker.name', "The donor picker, searched for the most common surname, [{$common}]", fn () => ConstituentSelect::make('donor_id')->getSearchResults($common)),
            $page('campaigns', 'Campaigns, drawn before what each has raised arrives', CampaignResource::getUrl('index')),
            new BenchmarkScenario('campaigns.raised', 'What every campaign has raised, added up', fn () => $this->revenue->byCampaign(Period::allTime())),
            $page('funds', 'Funds, drawn before what each has raised arrives', FundResource::getUrl('index')),
            new BenchmarkScenario('funds.raised', 'What every fund has raised, this fiscal year and in all', fn () => [
                $this->revenue->byFund($this->settings->fiscalYearToDate()),
                $this->revenue->byFund(Period::allTime()),
            ]),
            new BenchmarkScenario('export.active-donors', 'All Active Donors exported, every row read', fn () => iterator_count(ActiveDonors::forExport()->exportRows())),
            new BenchmarkScenario('mcp.lapsed', 'Lapsed donors over MCP, the first page', fn () => $this->lapsed->find('lybunt', null, null, 1)),
            new BenchmarkScenario('receipts.preview', "What the dialog shows before last year's statements are run", fn () => $this->preflight->previewForYear($lastYear)),
            new BenchmarkScenario('receipts.preview-gifts', 'What the dialog shows before every gift still waiting is receipted', fn () => $this->preflight->previewForUnacknowledged()),
            new BenchmarkScenario('receipts.listing', "The first page of last year's statements run, as one job lists it", fn () => $this->preflight->pagesForRun($statements)->current()),
            ...$this->reporting(),
        ];
    }

    /**
     * The profiles that list the most people: the organization with the
     * most, and the person with the most connections.
     *
     * @param  Closure(string, string, string): BenchmarkScenario  $page
     * @return list<BenchmarkScenario>
     */
    private function ties(Closure $page): array
    {
        $most = fn (string $model, string $column): mixed => $model::query()->toBase()->select($column)->groupBy($column)->orderByRaw('count(*) desc')->orderBy($column)->value($column);
        $profiles = [
            ['profile.organization', 'The profile of the organization with the most people', $most(Affiliation::class, 'organization_id')],
            ['profile.connections', 'The profile of the person with the most connections', $most(ConstituentConnection::class, 'from_constituent_id')],
        ];

        return array_values(array_map(
            fn (array $profile): BenchmarkScenario => $page($profile[0], $profile[1], ConstituentResource::getUrl('view', ['record' => $profile[2]])),
            array_filter($profiles, fn (array $profile): bool => $profile[2] !== null),
        ));
    }

    /**
     * Queries a reporting tool would send to the reporting views, which
     * only PostgreSQL has.
     *
     * @return list<BenchmarkScenario>
     */
    private function reporting(): array
    {
        if ($this->connection->getDriverName() !== 'pgsql') {
            return [];
        }

        $queries = [
            'reporting.revenue-by-year' => ['Revenue by fiscal year, from reporting_gifts', 'select fiscal_year, currency, sum(amount_cents) from reporting_gifts group by fiscal_year, currency'],
            'reporting.top-donors' => ['The fifty donors who have given most, from reporting_donors', 'select constituent_id, lifetime_cents, gift_count from reporting_donors order by lifetime_cents desc limit 50'],
            'reporting.funds' => ['Every fund with its totals, from reporting_funds', 'select * from reporting_funds'],
            'reporting.campaigns' => ['Every campaign with its totals, from reporting_campaigns', 'select * from reporting_campaigns'],
            'reporting.retention' => ['Retention for every fiscal year, from reporting_retention', 'select * from reporting_retention'],
        ];

        $scenarios = [];

        foreach ($queries as $name => [$description, $sql]) {
            $scenarios[] = new BenchmarkScenario($name, $description, fn () => $this->connection->select($sql));
        }

        return $scenarios;
    }
}
