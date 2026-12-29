<?php

declare(strict_types=1);

use App\Enums\AffiliationRole;
use App\Enums\GiftStatus;
use App\Enums\PaymentMethod;
use App\Enums\SoftCreditType;
use App\Enums\TributeType;
use App\Livewire\QuickGift;
use App\Models\Affiliation;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\User;
use App\Services\Giving\Data\Period;
use App\Services\Giving\GivingSummaryService;
use App\Services\Giving\RevenueService;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Repeater;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * The Quick Gift slide-over, opened by a signed-in member of staff.
 */
function openQuickGift(?User $staff = null): Testable
{
    Repeater::fake();

    return Livewire::actingAs($staff ?? User::factory()->create())
        ->test(QuickGift::class)
        ->mountAction('quickGift');
}

it('records a gift to one fund and posts it at once', function () {
    $staff = User::factory()->create();
    $donor = Constituent::factory()->create();
    $fund = Fund::factory()->create();
    $campaign = Campaign::factory()->create();

    openQuickGift($staff)
        ->fillForm([
            'donor_id' => $donor->id,
            'amount' => '125.50',
            'gift_date' => '2026-12-01',
            'payment_method' => PaymentMethod::Check->value,
            'check_number' => '4410',
            'fund_id' => $fund->id,
            'campaign_id' => $campaign->id,
            'memo' => 'Dropped off at the front desk',
        ])
        ->callMountedAction()
        ->assertHasNoErrors()
        ->assertNotified('Gift recorded')
        ->assertDispatched('gift-recorded');

    $gift = Gift::query()->sole();

    expect($gift->only(['donor_id', 'amount_cents', 'tax_deductible_cents', 'fair_market_value_cents', 'currency', 'status', 'payment_method', 'check_number', 'memo', 'is_anonymous', 'created_by']))->toBe([
        'donor_id' => $donor->id,
        'amount_cents' => 12_550,
        'tax_deductible_cents' => 12_550,
        'fair_market_value_cents' => 0,
        'currency' => 'USD',
        'status' => GiftStatus::Posted,
        'payment_method' => PaymentMethod::Check,
        'check_number' => '4410',
        'memo' => 'Dropped off at the front desk',
        'is_anonymous' => false,
        'created_by' => $staff->id,
    ])
        ->and($gift->gift_date->toDateString())->toBe('2026-12-01')
        ->and($gift->designations()->sole()->only(['fund_id', 'campaign_id', 'amount_cents']))
        ->toBe(['fund_id' => $fund->id, 'campaign_id' => $campaign->id, 'amount_cents' => 12_550]);
});

it('starts with today\'s date and a check as the payment method', function () {
    $this->travelTo('2026-12-12 10:00:00');

    openQuickGift()->assertSchemaStateSet([
        'gift_date' => '2026-12-12',
        'payment_method' => PaymentMethod::Check,
        'split' => false,
        'has_soft_credits' => false,
        'has_tribute' => false,
        'has_tax_override' => false,
    ]);
});

it('reads the typed amount as exact cents', function (string $typed, int $cents) {
    openQuickGift()
        ->fillForm([
            'donor_id' => Constituent::factory()->create()->id,
            'amount' => $typed,
            'gift_date' => '2026-12-01',
            'fund_id' => Fund::factory()->create()->id,
        ])
        ->callMountedAction()
        ->assertHasNoErrors();

    expect(Gift::query()->sole()->amount_cents)->toBe($cents);
})->with([
    'an amount a float would round down' => ['4.35', 435],
    'cents only' => ['0.29', 29],
    'thousands separators' => ['1,250.07', 125_007],
    'whole dollars' => ['50', 5_000],
    'a large gift' => ['1000000.01', 100_000_001],
]);

it('refuses an amount that is not money', function (string $typed) {
    openQuickGift()
        ->fillForm([
            'donor_id' => Constituent::factory()->create()->id,
            'amount' => $typed,
            'gift_date' => '2026-12-01',
            'fund_id' => Fund::factory()->create()->id,
        ])
        ->callMountedAction()
        ->assertHasFormErrors(['amount']);

    $this->assertDatabaseCount('gifts', 0);
})->with([
    'words' => ['fifty'],
    'three decimal places' => ['10.005'],
    'a negative amount' => ['-20'],
    'nothing' => [''],
]);

it('needs a donor, a date, and a fund', function () {
    openQuickGift()
        ->fillForm(['amount' => '50', 'gift_date' => null])
        ->callMountedAction()
        ->assertHasFormErrors(['donor_id' => 'required', 'gift_date' => 'required', 'fund_id' => 'required']);

    $this->assertDatabaseCount('gifts', 0);
});

it('splits a gift across funds when the rows add up to the gift', function () {
    $donor = Constituent::factory()->create();
    [$building, $general] = Fund::factory()->count(2)->create()->all();
    $campaign = Campaign::factory()->create();

    openQuickGift()
        ->fillForm([
            'donor_id' => $donor->id,
            'amount' => '1,000.00',
            'gift_date' => '2026-12-01',
            'split' => true,
            'designations' => [
                ['fund_id' => $building->id, 'campaign_id' => $campaign->id, 'amount' => '600.25'],
                ['fund_id' => $general->id, 'campaign_id' => null, 'amount' => '399.75'],
            ],
        ])
        ->callMountedAction()
        ->assertHasNoErrors()
        ->assertNotified('Gift recorded');

    $gift = Gift::query()->sole();

    expect($gift->amount_cents)->toBe(100_000)
        ->and($gift->designations()->orderBy('id')->get()->map->only(['fund_id', 'campaign_id', 'amount_cents'])->all())->toBe([
            ['fund_id' => $building->id, 'campaign_id' => $campaign->id, 'amount_cents' => 60_025],
            ['fund_id' => $general->id, 'campaign_id' => null, 'amount_cents' => 39_975],
        ]);
});

it('refuses a split that does not add up to the gift', function (string $first, string $second, string $message) {
    [$building, $general] = Fund::factory()->count(2)->create()->all();

    openQuickGift()
        ->fillForm([
            'donor_id' => Constituent::factory()->create()->id,
            'amount' => '1000',
            'gift_date' => '2026-12-01',
            'split' => true,
            'designations' => [
                ['fund_id' => $building->id, 'amount' => $first],
                ['fund_id' => $general->id, 'amount' => $second],
            ],
        ])
        ->callMountedAction()
        ->assertHasFormErrors(['designations' => $message]);

    $this->assertDatabaseCount('gifts', 0);
    $this->assertDatabaseCount('gift_designations', 0);
})->with([
    'a cent short' => ['600.00', '399.99', 'The designations total $999.99, but the gift is $1,000.00.'],
    'a cent over' => ['600.00', '400.01', 'The designations total $1,000.01, but the gift is $1,000.00.'],
    'well short' => ['250', '250', 'The designations total $500.00, but the gift is $1,000.00.'],
]);

it('shows what is left to designate as the split is filled in', function (array $rows, string $remainder) {
    $fund = Fund::factory()->create();

    openQuickGift()
        ->fillForm([
            'amount' => '1000',
            'split' => true,
            'designations' => array_map(fn (string $amount): array => ['fund_id' => $fund->id, 'amount' => $amount], $rows),
        ])
        ->assertMountedActionModalSee($remainder);
})->with([
    'nothing entered' => [['', ''], '$1,000.00 left to designate'],
    'part entered' => [['600.25', ''], '$399.75 left to designate'],
    'all entered' => [['600.25', '399.75'], 'Fully designated'],
    'too much entered' => [['600.25', '400'], '$0.25 over the gift amount'],
]);

it('attaches soft credits without adding them to anyone\'s revenue', function () {
    [$donor, $spouse, $solicitor] = Constituent::factory()->count(3)->create()->all();

    openQuickGift()
        ->fillForm([
            'donor_id' => $donor->id,
            'amount' => '500',
            'gift_date' => '2026-12-01',
            'fund_id' => Fund::factory()->create()->id,
            'has_soft_credits' => true,
            'soft_credits' => [
                ['constituent_id' => $spouse->id, 'type' => SoftCreditType::HouseholdMember->value, 'amount' => ''],
                ['constituent_id' => $solicitor->id, 'type' => SoftCreditType::Solicitor->value, 'amount' => '125.00'],
            ],
        ])
        ->callMountedAction()
        ->assertHasNoErrors()
        ->assertNotified('Gift recorded');

    $gift = Gift::query()->sole();
    $summaries = app(GivingSummaryService::class);

    expect($gift->softCredits()->orderBy('id')->get()->map->only(['constituent_id', 'type', 'amount_cents'])->all())->toBe([
        ['constituent_id' => $spouse->id, 'type' => SoftCreditType::HouseholdMember, 'amount_cents' => 50_000],
        ['constituent_id' => $solicitor->id, 'type' => SoftCreditType::Solicitor, 'amount_cents' => 12_500],
    ])
        ->and(app(RevenueService::class)->total(Period::allTime())->get('USD'))->toBe(50_000)
        ->and($summaries->forConstituent($donor)->get('USD')?->hardCreditCents)->toBe(50_000)
        ->and($summaries->forConstituent($spouse)->get('USD')?->hardCreditCents)->toBe(0)
        ->and($summaries->forConstituent($spouse)->get('USD')?->softCreditCents)->toBe(50_000);
});

it('records what the donor received and how much is deductible', function (array $override, int $fairMarketValueCents, int $taxDeductibleCents) {
    openQuickGift()
        ->fillForm([
            'donor_id' => Constituent::factory()->create()->id,
            'amount' => '250',
            'gift_date' => '2026-12-01',
            'fund_id' => Fund::factory()->create()->id,
            'has_tax_override' => true,
            ...$override,
        ])
        ->callMountedAction()
        ->assertHasNoErrors();

    expect(Gift::query()->sole()->only(['amount_cents', 'fair_market_value_cents', 'tax_deductible_cents']))->toBe([
        'amount_cents' => 25_000,
        'fair_market_value_cents' => $fairMarketValueCents,
        'tax_deductible_cents' => $taxDeductibleCents,
    ]);
})->with([
    'nothing is deductible' => [['tax_deductible' => '0'], 0, 0],
    'a dinner was received' => [['fair_market_value' => '85.00'], 8_500, 16_500],
    'a dinner and a stated deductible amount' => [['fair_market_value' => '85.00', 'tax_deductible' => '100'], 8_500, 10_000],
    'the override is left blank' => [[], 0, 25_000],
]);

it('ignores a deductible override once its toggle is switched off', function () {
    openQuickGift()
        ->fillForm([
            'donor_id' => Constituent::factory()->create()->id,
            'amount' => '250',
            'gift_date' => '2026-12-01',
            'fund_id' => Fund::factory()->create()->id,
            'has_tax_override' => true,
            'tax_deductible' => '0',
        ])
        ->fillForm(['has_tax_override' => false])
        ->callMountedAction()
        ->assertHasNoErrors();

    expect(Gift::query()->sole()->tax_deductible_cents)->toBe(25_000);
});

it('records a tribute with the gift', function () {
    openQuickGift()
        ->fillForm([
            'donor_id' => Constituent::factory()->create()->id,
            'amount' => '100',
            'gift_date' => '2026-12-01',
            'fund_id' => Fund::factory()->create()->id,
            'has_tribute' => true,
            'tribute_type' => TributeType::InMemoryOf->value,
            'honoree_name' => 'Rosa Marsh',
            'notifyee_name' => 'Dana Marsh',
            'notifyee_email' => 'Dana@Example.org',
        ])
        ->callMountedAction()
        ->assertHasNoErrors();

    expect(Gift::query()->sole()->tribute()->sole()->only(['type', 'honoree_name', 'notifyee_name', 'notifyee_email']))->toBe([
        'type' => TributeType::InMemoryOf,
        'honoree_name' => 'Rosa Marsh',
        'notifyee_name' => 'Dana Marsh',
        'notifyee_email' => 'dana@example.org',
    ]);
});

it('keeps a gift anonymous for a donor who asks for that, and for one gift when switched on', function (bool $donorIsAnonymous, bool $switchedOn, bool $expected) {
    openQuickGift()
        ->fillForm([
            'donor_id' => Constituent::factory()->create(['anonymous_donor' => $donorIsAnonymous])->id,
            'amount' => '100',
            'gift_date' => '2026-12-01',
            'fund_id' => Fund::factory()->create()->id,
            'is_anonymous' => $switchedOn,
        ])
        ->callMountedAction()
        ->assertHasNoErrors();

    expect(Gift::query()->sole()->is_anonymous)->toBe($expected);
})->with([
    'a named donor' => [false, false, false],
    'an anonymous donor' => [true, false, true],
    'a named donor, this gift only' => [false, true, true],
]);

it('saves a draft that stays out of revenue', function () {
    openQuickGift()
        ->fillForm([
            'donor_id' => Constituent::factory()->create()->id,
            'amount' => '75',
            'gift_date' => '2026-12-01',
            'fund_id' => Fund::factory()->create()->id,
        ])
        ->callMountedAction(['draft' => true])
        ->assertHasNoErrors()
        ->assertNotified('Draft saved');

    expect(Gift::query()->sole()->only(['status', 'amount_cents', 'posted_at']))->toBe(['status' => GiftStatus::Draft, 'amount_cents' => 7_500, 'posted_at' => null])
        ->and(app(RevenueService::class)->total(Period::allTime())->get('USD'))->toBeNull();
});

it('shows the reason and records nothing when a ledger rule refuses the gift', function () {
    $donor = Constituent::factory()->create();

    openQuickGift()
        ->fillForm([
            'donor_id' => $donor->id,
            'amount' => '100',
            'gift_date' => '2026-12-01',
            'fund_id' => Fund::factory()->create()->id,
            'has_soft_credits' => true,
            'soft_credits' => [['constituent_id' => $donor->id, 'type' => SoftCreditType::Solicitor->value, 'amount' => '']],
        ])
        ->callMountedAction()
        ->assertNotified('That could not be saved')
        ->assertNotDispatched('gift-recorded')
        ->assertActionMounted('quickGift');

    $this->assertDatabaseCount('gifts', 0);
    $this->assertDatabaseCount('soft_credits', 0);
});

it('offers only the funds and campaigns that are in use', function () {
    $fund = Fund::factory()->create(['name' => 'General Fund']);
    $campaign = Campaign::factory()->create(['name' => 'Spring Appeal']);
    Fund::factory()->archived()->create(['name' => 'Retired Fund']);
    Campaign::factory()->archived()->create(['name' => 'Closed Appeal']);

    $quickGift = openQuickGift()->instance();
    $fields = $quickGift->getSchema((string) $quickGift->getMountedActionSchemaName())?->getFlatFields(withHidden: true) ?? [];

    expect($fields['fund_id']->getOptions())->toBe([$fund->id => 'General Fund'])
        ->and($fields['campaign_id']->getOptions())->toBe([$campaign->id => 'Spring Appeal']);
});

it('offers to credit who advises the donor-advised fund a gift came from, and credits no one until asked', function () {
    $sponsor = Constituent::factory()->organization()->create(['organization_name' => 'Lakeshore Charitable Fund', 'display_name' => 'Lakeshore Charitable Fund']);
    $ada = Constituent::factory()->create(['display_name' => 'Ada Vale']);
    $at = fn (Constituent $person, array $attributes = []) => Affiliation::factory()->create(['constituent_id' => $person->id, 'organization_id' => $sponsor->id, 'role' => AffiliationRole::DafAdvisor, ...$attributes]);
    $at($ada);
    // None of these advises a fund there now.
    $at(Constituent::factory()->create(['display_name' => 'Ben Hart']), ['ended_on' => '2024-01-31']);
    $at(Constituent::factory()->create(['display_name' => 'Cy Lund']), ['role' => AffiliationRole::Employee]);
    $at(Constituent::factory()->create(['display_name' => 'Dee Moss', 'is_deceased' => true]));
    $credit = TestAction::make("creditAdvisor{$ada->id}")->schemaComponent('advisorCredit', schema: 'mountedActionSchema0');

    $form = openQuickGift()
        ->assertMountedActionModalDontSee('advises a fund')
        ->fillForm(['donor_id' => $sponsor->id, 'amount' => '500', 'fund_id' => Fund::factory()->create()->id])
        ->assertMountedActionModalSee('Ada Vale advises a fund at Lakeshore Charitable Fund. Did they recommend this gift?')
        ->assertMountedActionModalSee('Credit Ada Vale')
        ->assertMountedActionModalDontSee('Credit Ben Hart')
        ->assertMountedActionModalDontSee('Credit Cy Lund')
        ->assertMountedActionModalDontSee('Credit Dee Moss')
        ->assertSchemaStateSet(['has_soft_credits' => false]);

    $form->callAction($credit)
        ->assertSchemaStateSet(['has_soft_credits' => true])
        ->assertMountedActionModalDontSee('advises a fund')
        ->callMountedAction()
        ->assertHasNoErrors();

    $gift = Gift::query()->sole();
    expect($gift->donor_id)->toBe($sponsor->id)
        ->and($gift->softCredits()->sole()->only(['constituent_id', 'type', 'amount_cents']))->toBe(['constituent_id' => $ada->id, 'type' => SoftCreditType::DafAdvisor, 'amount_cents' => 50_000]);
});

it('stops asking who recommended a gift once one of several advisors is credited', function () {
    $sponsor = Constituent::factory()->organization()->create();
    [$ada, $ben] = Constituent::factory()->count(2)->sequence(['display_name' => 'Ada Vale'], ['display_name' => 'Ben Hart'])->create()->all();
    Affiliation::factory()->count(2)->sequence(['constituent_id' => $ada->id], ['constituent_id' => $ben->id])
        ->create(['organization_id' => $sponsor->id, 'role' => AffiliationRole::DafAdvisor]);

    openQuickGift()
        ->fillForm(['donor_id' => $sponsor->id])
        ->assertMountedActionModalSee('Did one of them recommend this gift?')
        ->assertMountedActionModalSee('Credit Ben Hart')
        ->callAction(TestAction::make("creditAdvisor{$ada->id}")->schemaComponent('advisorCredit', schema: 'mountedActionSchema0'))
        ->assertMountedActionModalDontSee('Did one of them recommend this gift?')
        ->assertMountedActionModalDontSee('Credit Ben Hart');
});

it('counts the advisors of a sponsor that has many, and says nothing of any other donor', function () {
    $sponsor = Constituent::factory()->organization()->create(['organization_name' => 'Lakeshore Charitable Fund', 'display_name' => 'Lakeshore Charitable Fund']);
    Affiliation::factory()->count(4)->create(['organization_id' => $sponsor->id, 'role' => AffiliationRole::DafAdvisor]);

    openQuickGift()
        ->fillForm(['donor_id' => $sponsor->id])
        ->assertMountedActionModalSee('4 people advise a fund at Lakeshore Charitable Fund.')
        ->assertMountedActionModalDontSee('Credit ')
        ->fillForm(['donor_id' => Constituent::factory()->organization()->create()->id])
        ->assertMountedActionModalDontSee('advise a fund');
});
