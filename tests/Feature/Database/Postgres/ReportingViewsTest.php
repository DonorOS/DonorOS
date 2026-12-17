<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\ReversalReason;
use App\Enums\SoftCreditType;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\OrganizationSetting;
use App\Services\Giving\Data\FundRevenue;
use App\Services\Giving\Data\Period;
use App\Services\Giving\DonorRetentionService;
use App\Services\Giving\GivingSummaryService;
use App\Services\Giving\RevenueService;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Reporting\ReportingViews;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The reporting views are read by tools outside DonorOS. Each is held to the
 * columns reports rely on, to the guide that lists them, and to the answers
 * the giving services give.
 */

/**
 * The view's columns, in order.
 *
 * @return list<string>
 */
function reportingViewColumns(string $view): array
{
    return DB::table('information_schema.columns')
        ->whereRaw('table_schema = current_schema()')
        ->where('table_name', $view)
        ->orderBy('ordinal_position')
        ->pluck('column_name')
        ->all();
}

/**
 * The view's columns, each with its type as the guide writes it, in order.
 *
 * @return list<string>
 */
function reportingViewColumnTypes(string $view): array
{
    return DB::table('information_schema.columns')
        ->whereRaw('table_schema = current_schema()')
        ->where('table_name', $view)
        ->orderBy('ordinal_position')
        ->get()
        ->map(fn (stdClass $column): string => $column->column_name.' '.match (true) {
            $column->data_type === 'character' => "character({$column->character_maximum_length})",
            $column->data_type === 'character varying' => 'text',
            $column->data_type === 'numeric' && $column->numeric_precision !== null => "numeric({$column->numeric_precision},{$column->numeric_scale})",
            default => $column->data_type,
        })
        ->all();
}

/**
 * The columns `docs/reporting.md` lists for a view, each with its type: the
 * first two cells of each row of the table under the view's heading.
 *
 * @return list<string>
 */
function reportingGuideColumnTypes(string $view): array
{
    $section = Str::of((string) file_get_contents(base_path('docs/reporting.md')))
        ->after("### `{$view}`")
        ->before("\n#")
        ->toString();

    preg_match_all('/^\| `([a-z0-9_]+)` \| ([^|]+) \|/m', $section, $matches, PREG_SET_ORDER);

    return array_map(fn (array $match): string => $match[1].' '.trim($match[2]), $matches);
}

/**
 * What each fiscal year's row of `reporting_retention` should hold, from
 * `DonorRetentionService`, for every row the view has.
 *
 * @return array<int, array{int, int, int, int, ?float}>
 */
function retentionTheServiceCounts(): array
{
    $settings = app(OrganizationSettingsService::class);
    $startMonth = $settings->current()->fiscal_year_start_month;
    $expected = [];

    foreach (DB::table('reporting_retention')->orderBy('fiscal_year')->pluck('fiscal_year') as $year) {
        $date = sprintf('%d-%02d-01', $year, $startMonth);
        $retention = app(DonorRetentionService::class)->between($settings->previousFiscalYear($date), $settings->fiscalYear($date));
        $expected[(int) $year] = [
            $retention->previousDonors,
            $retention->currentDonors,
            $retention->retainedDonors,
            $retention->newDonors,
            $retention->rate === null ? null : round($retention->rate, 4),
        ];
    }

    return $expected;
}

/**
 * Each fiscal year's row of `reporting_retention`, in the shape of
 * `retentionTheServiceCounts()`.
 *
 * @return array<int, array{int, int, int, int, ?float}>
 */
function retentionTheViewCounts(): array
{
    return DB::table('reporting_retention')
        ->orderBy('fiscal_year')
        ->get()
        ->mapWithKeys(fn (stdClass $row): array => [(int) $row->fiscal_year => [
            (int) $row->previous_donors,
            (int) $row->donors,
            (int) $row->retained_donors,
            (int) $row->new_donors,
            $row->retention_rate === null ? null : (float) $row->retention_rate,
        ]])
        ->all();
}

it('has the columns reports rely on, and no others', function () {
    $recorded = require base_path('tests/Fixtures/Reporting/view-columns.php');

    expect(array_keys($recorded))->toBe(ReportingViews::VIEWS);

    foreach ($recorded as $view => $columns) {
        expect(reportingViewColumns($view))->toBe($columns, "{$view} no longer has the columns recorded for it.");
    }
});

it('lists in the guide each column of each view with its type, in order', function () {
    foreach (ReportingViews::VIEWS as $view) {
        expect(reportingGuideColumnTypes($view))->toBe(reportingViewColumnTypes($view), "docs/reporting.md does not list the columns of {$view} as they are.");
    }
});

it('answers as the giving services do, over the demo nonprofit', function () {
    seedDemoNonprofit();

    $settings = app(OrganizationSettingsService::class);
    $revenue = app(RevenueService::class);
    $currency = $settings->currency();
    $thisYear = $settings->fiscalYear((string) DB::scalar('select current_date'));
    $fiscalYear = (int) substr((string) $thisYear->from, 0, 4);

    $sums = fn (string $view, string $key, ?Closure $where = null): array => DB::table($view)
        ->when($where !== null, fn ($query) => $where($query))
        ->groupBy($key)
        ->orderBy($key)
        ->selectRaw("{$key} as grouped, sum(amount_cents) as cents")
        ->get()
        ->mapWithKeys(fn (stdClass $row): array => [$row->grouped => (int) $row->cents])
        ->all();

    expect($sums('reporting_gifts', 'currency'))->toBe($revenue->total(Period::allTime())->all())
        ->and($sums('reporting_gifts', 'currency', fn ($query) => $query->where('fiscal_year', $fiscalYear)))->toBe($revenue->total($thisYear)->all());

    $byFund = fn (Period $period): array => $revenue->byFund($period)
        ->filter(fn (FundRevenue $line): bool => $line->currency === $currency && $line->revenueCents !== 0)
        ->mapWithKeys(fn (FundRevenue $line): array => [$line->fundId => $line->revenueCents])
        ->sortKeys()
        ->all();

    $funds = DB::table('reporting_funds')->orderBy('fund_id')->get();

    expect($funds->where('lifetime_cents', '!=', 0)->mapWithKeys(fn (stdClass $fund): array => [$fund->fund_id => (int) $fund->lifetime_cents])->all())
        ->toBe($byFund(Period::allTime()))
        ->and($funds->where('current_fiscal_year_cents', '!=', 0)->mapWithKeys(fn (stdClass $fund): array => [$fund->fund_id => (int) $fund->current_fiscal_year_cents])->all())
        ->toBe($byFund($thisYear))
        ->and($funds->pluck('current_fiscal_year')->unique()->all())->toBe([$fiscalYear]);

    $raised = $revenue->byCampaign(Period::allTime());
    $raisedThisYear = $revenue->byCampaign($thisYear);

    foreach (DB::table('reporting_campaigns')->get() as $campaign) {
        expect((int) $campaign->lifetime_cents)->toBe($raised->get($campaign->campaign_id)?->get($campaign->currency) ?? 0)
            ->and((int) $campaign->current_fiscal_year_cents)->toBe($raisedThisYear->get($campaign->campaign_id)?->get($campaign->currency) ?? 0);
    }

    $donors = DB::table('reporting_donors')->get()->keyBy('constituent_id');
    $softCredits = $sums('reporting_soft_credits', 'constituent_id');
    $giving = app(GivingSummaryService::class);

    expect($donors)->toHaveCount(Constituent::query()->count());

    foreach (Constituent::query()->orderBy('id')->get() as $constituent) {
        $summary = $giving->forConstituent($constituent)->get($currency);
        $donor = $donors->get($constituent->id);

        expect([(int) $donor->lifetime_cents, (int) $donor->gift_count, $donor->first_gift_date, $donor->last_gift_date])
            ->toBe([$summary?->hardCreditCents ?? 0, $summary?->giftCount ?? 0, $summary?->firstGiftOn?->toDateString(), $summary?->lastGiftOn?->toDateString()], "Constituent {$constituent->id}")
            ->and($softCredits[$constituent->id] ?? 0)->toBe($summary?->softCreditCents ?? 0, "Constituent {$constituent->id}");
    }

    expect(retentionTheViewCounts())->toBe(retentionTheServiceCounts())
        ->and(array_key_last(retentionTheViewCounts()))->toBe($fiscalYear);

    $acknowledged = DB::table('reporting_gifts')->pluck('is_acknowledged', 'gift_id');

    expect(Gift::query()->acknowledged()->pluck('id')->map(fn (int $id): mixed => $acknowledged[$id])->unique()->values()->all())->toBe([true])
        ->and(Gift::query()->unacknowledged()->pluck('id')->map(fn (int $id): mixed => $acknowledged[$id])->unique()->values()->all())->toBe([false]);
});

it('leaves drafts out, and nets a reversal in every view', function () {
    $donor = Constituent::factory()->create();
    $friend = Constituent::factory()->create();
    $gift = recordGift($donor, 10_000, softCredits: [new SoftCreditData($friend, SoftCreditType::PeerToPeer)]);
    Gift::factory()->create(['donor_id' => $donor->id, 'amount_cents' => 99_900]);

    $refund = app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, 4_000, '2026-04-01');

    expect(DB::table('reporting_gifts')->orderBy('gift_id')->get(['gift_id', 'entry_type', 'reverses_gift_id', 'reversal_reason', 'amount_cents', 'amount', 'is_acknowledged'])->map(fn (stdClass $row): array => (array) $row)->all())
        ->toBe([
            ['gift_id' => $gift->id, 'entry_type' => 'gift', 'reverses_gift_id' => null, 'reversal_reason' => null, 'amount_cents' => 10_000, 'amount' => '100.00', 'is_acknowledged' => false],
            ['gift_id' => $refund->id, 'entry_type' => 'reversal', 'reverses_gift_id' => $gift->id, 'reversal_reason' => 'refund', 'amount_cents' => -4_000, 'amount' => '-40.00', 'is_acknowledged' => null],
        ])
        ->and((int) DB::table('reporting_gift_designations')->sum('amount_cents'))->toBe(6_000)
        ->and(DB::table('reporting_gift_designations')->pluck('gift_id')->sort()->values()->all())->toBe([$gift->id, $refund->id])
        ->and(DB::table('reporting_soft_credits')->where('constituent_id', $friend->id)->sum('amount_cents'))->toEqual(6_000)
        ->and(DB::table('reporting_soft_credits')->pluck('hard_credit_constituent_id')->unique()->all())->toBe([$donor->id]);

    $donorRow = fn (): stdClass => DB::table('reporting_donors')->where('constituent_id', $donor->id)->sole();

    expect([(int) $donorRow()->lifetime_cents, (int) $donorRow()->gift_count, $donorRow()->first_gift_date, $donorRow()->lifetime_amount])
        ->toBe([6_000, 1, '2026-03-15', '60.00']);

    app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, 6_000, '2026-05-01');

    expect([(int) $donorRow()->lifetime_cents, (int) $donorRow()->gift_count, $donorRow()->first_gift_date, $donorRow()->last_gift_date])
        ->toBe([0, 0, null, null]);
});

it('reckons the fiscal year from the month the organization\'s year starts', function () {
    OrganizationSetting::factory()->create(['fiscal_year_start_month' => 7]);
    app(OrganizationSettingsService::class)->forget();

    $donor = Constituent::factory()->create();
    $june = recordGift($donor, 1_000, giftDate: '2026-06-30');
    $july = recordGift($donor, 2_000, giftDate: '2026-07-01');

    expect(DB::table('reporting_gifts')->orderBy('gift_id')->get(['gift_id', 'calendar_year', 'fiscal_year', 'fiscal_year_label'])->map(fn (stdClass $row): array => (array) $row)->all())
        ->toBe([
            ['gift_id' => $june->id, 'calendar_year' => 2026, 'fiscal_year' => 2025, 'fiscal_year_label' => 'FY 2025–26'],
            ['gift_id' => $july->id, 'calendar_year' => 2026, 'fiscal_year' => 2026, 'fiscal_year_label' => 'FY 2026–27'],
        ])
        ->and(DB::table('reporting_gift_designations')->orderBy('gift_id')->pluck('fiscal_year')->all())->toBe([2025, 2026])
        ->and(DB::table('reporting_retention')->where('fiscal_year', 2026)->value('fiscal_year_label'))->toBe('FY 2026–27')
        ->and(retentionTheViewCounts())->toBe(retentionTheServiceCounts())
        ->and(retentionTheViewCounts()[2026])->toBe([1, 1, 1, 0, 1.0]);
});

it('sends a person\'s mail to their own address, or else to their household\'s', function () {
    [$primary, $spouse] = couple();
    Address::factory()->primary()->create(['household_id' => $primary->household_id, 'line1' => '200 Mill Street', 'city' => 'Riverbend']);
    Address::factory()->primary()->ownedBy($spouse)->create(['line1' => '9 Shore Road', 'line2' => null, 'city' => 'Lakeside']);

    $contacts = DB::table('reporting_donor_contacts')->get()->keyBy('constituent_id');
    $donors = DB::table('reporting_donors')->get()->keyBy('constituent_id');

    expect([$contacts[$primary->id]->address_line1, $contacts[$primary->id]->city, $donors[$primary->id]->city])->toBe(['200 Mill Street', 'Riverbend', 'Riverbend'])
        ->and([$contacts[$spouse->id]->address_line1, $contacts[$spouse->id]->address_line2, $contacts[$spouse->id]->city, $donors[$spouse->id]->city])->toBe(['9 Shore Road', null, 'Lakeside', 'Lakeside']);
});

it('keeps who could read the views when a change has them built again', function () {
    DB::statement('CREATE ROLE reporting_views_reader NOLOGIN');
    DB::statement('GRANT SELECT ON reporting_gifts, reporting_funds TO reporting_views_reader');

    expectDatabaseToRefuse(fn () => DB::statement('ALTER TABLE funds ALTER COLUMN gl_code TYPE text'), 'used by a view');

    app(ReportingViews::class)->rebuild(fn () => DB::statement('ALTER TABLE funds ALTER COLUMN gl_code TYPE text'));

    $canRead = fn (string $view): bool => (bool) DB::scalar("select has_table_privilege('reporting_views_reader', ?, 'select')", [$view]);

    expect(app(ReportingViews::class)->exist())->toBeTrue()
        ->and($canRead('reporting_gifts'))->toBeTrue()
        ->and($canRead('reporting_funds'))->toBeTrue()
        ->and($canRead('reporting_donors'))->toBeFalse();
});

it('is measured by the benchmark as a reporting tool reads it', function () {
    $this->artisan('donoros:benchmark-seed', ['--constituents' => 150, '--gifts' => 900, '--years' => 3, '--seed' => 11])->assertSuccessful();
    $path = (string) tempnam(sys_get_temp_dir(), 'benchmark');

    $this->artisan('donoros:benchmark-run', ['scenarios' => ['reporting.*'], '--runs' => 1, '--json' => $path])->assertSuccessful();
    $results = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    unlink($path);

    expect(array_column($results, 'name'))->toBe(['reporting.revenue-by-year', 'reporting.top-donors', 'reporting.funds', 'reporting.campaigns', 'reporting.retention'])
        ->and(array_column($results, 'failure'))->each->toBeNull();
});
