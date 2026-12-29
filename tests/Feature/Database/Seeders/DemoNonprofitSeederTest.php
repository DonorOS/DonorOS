<?php

declare(strict_types=1);

use App\Actions\Imports\Data\ImportOptionsData;
use App\Actions\Imports\SaveImportMappingAction;
use App\Enums\ConstituentType;
use App\Enums\DemoAccount;
use App\Enums\DuplicateConfidence;
use App\Enums\GiftBatchStatus;
use App\Enums\GiftEntryType;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Enums\InteractionType;
use App\Enums\McpOutcome;
use App\Enums\PaymentMethod;
use App\Enums\PledgeStatus;
use App\Enums\RecurringPlanStatus;
use App\Enums\SoftCreditType;
use App\Models\Affiliation;
use App\Models\Constituent;
use App\Models\ConstituentConnection;
use App\Models\ConstituentMatchKey;
use App\Models\EmailAddress;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\GivingPage;
use App\Models\ImportRun;
use App\Models\Interaction;
use App\Models\McpAuditLog;
use App\Models\OrganizationSetting;
use App\Models\PhoneNumber;
use App\Models\Pledge;
use App\Models\Receipt;
use App\Models\RecurringPlan;
use App\Models\SoftCredit;
use App\Models\User;
use App\Services\Constituents\Data\DuplicatePair;
use App\Services\Constituents\DuplicateConstituentService;
use App\Services\DataHealth\DataHealthService;
use App\Services\Giving\Data\Period;
use App\Services\Giving\GivingSummaryService;
use App\Services\Giving\RevenueService;
use App\Services\Stewardship\StewardshipCuesService;
use Database\Seeders\DemoNonprofitSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

it('seeds 167 constituents: people on their own, families, and organizations', function () {
    seedDemoNonprofit();

    $householdsBySize = Constituent::query()
        ->whereNotNull('household_id')
        ->toBase()
        ->selectRaw('household_id, count(*) as members')
        ->groupBy('household_id')
        ->pluck('members')
        ->countBy()
        ->sortKeys();

    expect(Constituent::query()->where('type', ConstituentType::Individual)->count())->toBe(151)
        ->and(Constituent::query()->where('type', ConstituentType::Organization)->count())->toBe(16)
        ->and($householdsBySize->all())->toBe([1 => 53, 2 => 37, 3 => 8])
        ->and(Constituent::query()->active()->count())->toBe(164)
        ->and(ConstituentConnection::query()->count())->toBe(7)
        ->and(Affiliation::query()->current()->count())->toBe(17);
});

it('seeds one example of everything Data Health finds, and donors for every cue', function () {
    emailIsSetUp();
    seedDemoNonprofit();

    $health = app(DataHealthService::class);
    $duplicates = app(DuplicateConstituentService::class);
    $pairs = fn (DuplicateConfidence $confidence): array => collect($duplicates->page($confidence)->items())
        ->map(fn (DuplicatePair $pair): array => [$pair->first->constituent->display_name, $pair->second->constituent->display_name, $pair->reasons])
        ->all();

    expect($health->isChecking())->toBeFalse()
        ->and(collect($health->summary())->pluck('count', 'key')->all())->toBe([
            'likely-duplicates' => 2,
            'cannot-be-receipted' => 1,
            'deceased-with-open-items' => 1,
            'no-way-to-reach' => 1,
            'household-role-not-set' => 0,
            'incomplete-name' => 1,
            'dormant' => 2,
        ])
        ->and($pairs(DuplicateConfidence::Likely))->toBe([
            ['Diane Schmidt', 'Diane Schmidt', ['Same name and email address']],
            ['Josephine Arkwright', 'Josephine Arkwright', ['Same name and street address']],
        ])
        ->and($pairs(DuplicateConfidence::Possible))->toBe([
            ['Maria Brooks', 'Michelle Brooks', ['Similar name and the same postal code']],
        ])
        ->and(array_column(app(StewardshipCuesService::class)->cues(), 'count', 'key'))->toBe([
            'first-time-donors' => 2,
            'lapsed-donors' => 27,
            'recurring-attention' => 4,
            'expiring-cards' => 2,
        ]);
});

it('does not offer a couple who share an email address as a pair', function () {
    seedDemoNonprofit();

    $couple = Constituent::query()->where('last_name', 'Castellanos')->orderBy('id')->get();
    $pairs = app(DuplicateConstituentService::class)->pairs()->get();

    expect($couple->pluck('first_name')->all())->toBe(['Harold', 'June'])
        ->and($couple->pluck('household_id')->unique())->toHaveCount(1)
        ->and(EmailAddress::query()->where('email', 'castellanos.family@example.org')->count())->toBe(2)
        ->and($pairs->whereIn('constituent_id', $couple->modelKeys())->all())->toBe([])
        ->and($pairs->whereIn('other_constituent_id', $couple->modelKeys())->all())->toBe([]);
});

it('gives no two records a phone number by chance, and keeps the match keys of everyone it seeds', function () {
    seedDemoNonprofit();

    $numbers = PhoneNumber::query()->pluck('number');
    $keys = fn (): array => ConstituentMatchKey::query()->get()->map(fn (ConstituentMatchKey $key): string => "{$key->constituent_id} {$key->kind->value} {$key->key}")->sort()->values()->all();
    $seeded = $keys();

    OrganizationSetting::query()->update(['match_keys_built_at' => null]);
    buildMatchKeys();

    expect($numbers->count())->toBeGreaterThan(90)
        ->and($numbers->unique()->count())->toBe($numbers->count())
        ->and($seeded)->not->toBe([])
        ->and($keys())->toBe($seeded);
});

it('seeds three years of giving that reconcile to the cent', function () {
    seedDemoNonprofit();

    $revenue = app(RevenueService::class);
    $summaries = app(GivingSummaryService::class);
    $hardCreditCents = Constituent::query()->get()->sum(
        fn (Constituent $constituent): int => $summaries->forConstituent($constituent)->get('USD')->hardCreditCents ?? 0,
    );
    $unbalanced = Gift::query()->posted()->withSum('designations', 'amount_cents')->get()->filter(
        fn (Gift $gift): bool => (int) $gift->designations_sum_amount_cents !== $gift->amount_cents,
    );

    expect($revenue->total(Period::year(2024))->all())->toBe(['USD' => 23_355_000])
        ->and($revenue->total(Period::year(2025))->all())->toBe(['USD' => 26_076_783])
        ->and($revenue->total(Period::year(2026))->all())->toBe(['USD' => 21_194_925])
        ->and($revenue->byFund(Period::allTime())->sum('revenueCents'))->toBe(70_626_708)
        ->and($hardCreditCents)->toBe(70_626_708)
        ->and($unbalanced)->toBeEmpty();
});

it('seeds the situations a development office handles', function () {
    seedDemoNonprofit();

    $checks = Gift::query()->posted()->where('payment_method', PaymentMethod::Check);
    $gifts = Gift::query()->posted()->where('entry_type', GiftEntryType::Gift);
    // Unacknowledged gifts are counted with NOT IN rather than doesntHave(). PostgreSQL has no
    // statistics for rows written inside the test's transaction, and can plan the correlated
    // form as nested sequential scans that take minutes.
    $unacknowledged = (clone $gifts)->whereNotIn('id', DB::table('gift_receipt')->select('gift_id'));
    $draftsIn = fn (GiftBatchStatus $status): int => Gift::query()->draft()->whereRelation('batch', 'status', $status)->count();

    expect((clone $checks)->has('designations', '>', 1)->count())->toBe(35)
        ->and(SoftCredit::query()->where('type', SoftCreditType::DafAdvisor)->count())->toBe(10)
        ->and(SoftCredit::query()->where('type', SoftCreditType::EmployerMatch)->count())->toBe(10)
        ->and((clone $gifts)->where('tax_deductible_cents', 0)->count())->toBe(12)
        ->and($unacknowledged->count())->toBe(78)
        ->and(Gift::query()->posted()->where('entry_type', GiftEntryType::Reversal)->count())->toBe(7)
        ->and(RecurringPlan::query()->where('status', RecurringPlanStatus::Active)->count())->toBe(14)
        ->and(RecurringPlan::query()->where('status', RecurringPlanStatus::PastDue)->count())->toBe(2)
        ->and(RecurringPlan::query()->where('status', RecurringPlanStatus::Failed)->count())->toBe(2)
        ->and(Pledge::query()->where('status', PledgeStatus::Active)->count())->toBe(4)
        ->and(Pledge::query()->where('status', PledgeStatus::Fulfilled)->count())->toBe(1)
        ->and(Pledge::query()->where('status', PledgeStatus::WrittenOff)->count())->toBe(1)
        ->and($draftsIn(GiftBatchStatus::Closed))->toBe(6)
        ->and($draftsIn(GiftBatchStatus::Open))->toBe(4)
        ->and(Interaction::query()->where('type', InteractionType::Note)->count())->toBe(12)
        ->and(Interaction::query()->where('type', InteractionType::Task)->whereNull('completed_at')->count())->toBe(9);
});

it('seeds giving pages the public can open, and gifts made on them', function () {
    seedDemoNonprofit();

    expect(GivingPage::query()->orderBy('slug')->pluck('is_published', 'slug')->all())
        ->toBe(['building-for-tomorrow' => true, 'gala-sponsorships' => false, 'give' => true, 'year-end' => true])
        ->and(GivingPage::query()->where('is_default', true)->sole()->slug)->toBe('give')
        ->and(Fund::query()->where('is_public', true)->orderBy('name')->pluck('name')->all())
        ->toBe(['General Fund', 'Scholarship Fund', 'Youth Programs'])
        ->and(Gift::query()->posted()->whereNotNull('giving_page_id')->count())->toBe(6);

    $this->get('/give')->assertOk()->assertSee('Give to Mill Street Community Center');
});

it('seeds an import that finished, and a file of gifts that is ready to be matched and checked', function () {
    seedDemoNonprofit();

    $finished = ImportRun::query()->where('status', ImportRunStatus::Finished)->sole();
    $waiting = ImportRun::query()->where('status', ImportRunStatus::Mapping)->sole();

    expect($finished->only(['type', 'row_count', 'created_count', 'issue_count']))
        ->toBe(['type' => ImportType::Constituents, 'row_count' => 14, 'created_count' => 12, 'issue_count' => 2])
        ->and($finished->rows()->count())->toBe(14)
        ->and($finished->rows()->where('status', 'created')->whereNotNull('constituent_id')->count())->toBe(12)
        ->and($waiting->only(['type', 'original_filename', 'row_count']))->toBe(['type' => ImportType::Gifts, 'original_filename' => 'gifts-2023.csv', 'row_count' => 10])
        ->and($waiting->mapping)->toBe([
            0 => 'constituent_legacy_id', 1 => 'legacy_gift_id', 2 => 'gift_date', 3 => 'amount',
            4 => 'payment_method', 5 => 'check_number', 6 => 'fund', 7 => 'acknowledged',
        ]);

    $gifts = Gift::query()->count();
    $checked = app(SaveImportMappingAction::class)->handle($waiting, $waiting->mapping, ImportOptionsData::fromArray($waiting->options))->refresh();

    expect($checked->only(['status', 'new_count', 'match_count', 'issue_count']))
        ->toBe(['status' => ImportRunStatus::Ready, 'new_count' => 8, 'match_count' => 0, 'issue_count' => 2])
        ->and($checked->rows()->where('status', 'issue')->orderBy('row_number')->pluck('message')->all())->toBe([
            '"one hundred" is not an amount.',
            'No fund is named "Capital Campaign". Add it under Campaigns & Funds, or correct the name.',
        ])
        ->and(Gift::query()->count())->toBe($gifts);
});

it('seeds what staff did through AI connections, for the activity log and the via marks', function () {
    seedDemoNonprofit();

    $development = User::query()->where('email', DemoAccount::Development->email())->sole();
    $finance = User::query()->where('email', DemoAccount::Finance->email())->sole();
    $log = McpAuditLog::query();

    expect(Interaction::query()->where('created_via', 'Claude')->where('created_by', $development->id)->count())->toBe(2)
        ->and(GiftBatch::query()->where('created_via', 'Claude')->sole())
        ->status->toBe(GiftBatchStatus::Open)
        ->created_by->toBe($development->id)
        ->and((clone $log)->where('user_id', $development->id)->where('connection_name', 'Claude')->count())->toBeGreaterThan(5)
        ->and((clone $log)->where('user_id', $finance->id)->where('connection_name', 'Claude Code')->count())->toBe(4)
        ->and((clone $log)->where('outcome', McpOutcome::Refused)->count())->toBe(1)
        ->and((clone $log)->where('outcome', McpOutcome::Denied)->count())->toBe(1)
        ->and((clone $log)->where('created_at', '>', now())->exists())->toBeFalse()
        ->and(Passport::token()->newQuery()->where('user_id', $development->id)->sole()->scopes)->toBe(['mcp:read'])
        ->and(Passport::token()->newQuery()->where('user_id', $finance->id)->sole()->name)->toBe('Claude Code');
});

it('writes history up to the present and no further', function () {
    seedDemoNonprofit('2027-01-02 08:00:00');

    expect(now()->toDateTimeString())->toBe('2027-01-02 08:00:00')
        ->and(Constituent::query()->count())->toBe(167)
        ->and(Gift::query()->whereDate('gift_date', '<', '2025-01-01')->exists())->toBeFalse()
        ->and(Gift::query()->whereDate('gift_date', '>', '2027-01-02')->exists())->toBeFalse()
        ->and(Gift::query()->where('posted_at', '>', now())->exists())->toBeFalse()
        ->and(Receipt::query()->where('issued_at', '>', now())->exists())->toBeFalse()
        ->and(Interaction::query()->where('occurred_at', '>', now())->exists())->toBeFalse();
});

it('shows the password of the accounts it creates when it is run from the console', function () {
    $this->travelTo('2026-12-12 10:00:00');

    $this->artisan('db:seed', ['--class' => DemoNonprofitSeeder::class])
        ->expectsOutputToContain('Demo accounts, each with the password password:')
        ->assertSuccessful();

    expect(User::query()->count())->toBe(4);
});

it('shows no password on a public demo, where the sign-in page asks for none', function () {
    config(['donoros.demo.enabled' => true]);
    $this->travelTo('2026-12-12 10:00:00');

    $this->artisan('db:seed', ['--class' => DemoNonprofitSeeder::class])
        ->expectsOutputToContain('Demo accounts, which the sign-in page signs a visitor in to:')
        ->doesntExpectOutputToContain('password')
        ->assertSuccessful();

    expect(User::query()->count())->toBe(4);
});
