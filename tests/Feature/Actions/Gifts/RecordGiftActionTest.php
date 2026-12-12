<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\GiftData;
use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\Data\TributeData;
use App\Actions\Gifts\RecordGiftAction;
use App\Enums\GiftEntryType;
use App\Enums\GiftStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReversalReason;
use App\Enums\SoftCreditType;
use App\Enums\TributeType;
use App\Exceptions\InvariantViolationException;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\GiftBatch;
use App\Models\Pledge;
use App\Models\RecurringPlan;
use App\Models\User;

it('records and posts a gift on its own in one step', function () {
    $this->freezeTime();
    $donor = Constituent::factory()->create();
    $fund = Fund::factory()->create();
    $staff = User::factory()->create();

    $gift = recordGift($donor, 25_000, designations: [new DesignationData($fund)], recordedBy: $staff);

    expect($gift->status)->toBe(GiftStatus::Posted);
    $this->assertDatabaseHas('gifts', [
        'id' => $gift->id,
        'entry_type' => GiftEntryType::Gift,
        'status' => GiftStatus::Posted,
        'donor_id' => $donor->id,
        'gift_date' => '2026-03-15',
        'amount_cents' => 25_000,
        'currency' => 'USD',
        'fair_market_value_cents' => 0,
        'tax_deductible_cents' => 25_000,
        'payment_method' => PaymentMethod::Check,
        'created_by' => $staff->id,
        'posted_by' => $staff->id,
        'posted_at' => now(),
    ]);
    $this->assertDatabaseHas('gift_designations', ['gift_id' => $gift->id, 'fund_id' => $fund->id, 'amount_cents' => 25_000]);
});

it('keeps a gift a draft when it belongs to an open batch or is asked for as a draft', function (Closure $details) {
    $donor = Constituent::factory()->create();

    $gift = recordGift($donor, 25_000, ...$details());

    expect($gift->status)->toBe(GiftStatus::Draft)
        ->and($gift->posted_at)->toBeNull();
})->with([
    'in an open batch' => [fn () => ['batch' => GiftBatch::factory()->create()]],
    'asked for as a draft' => [fn () => ['asDraft' => true]],
]);

it('splits a gift across funds and campaigns by amount', function () {
    $donor = Constituent::factory()->create();
    $general = Fund::factory()->create();
    $building = Fund::factory()->create();
    $appeal = Campaign::factory()->create();

    $gift = recordGift($donor, 100_000, designations: [
        new DesignationData($general, 60_000, $appeal),
        new DesignationData($building, 40_000),
    ]);

    $this->assertDatabaseHas('gift_designations', ['gift_id' => $gift->id, 'fund_id' => $general->id, 'campaign_id' => $appeal->id, 'amount_cents' => 60_000]);
    $this->assertDatabaseHas('gift_designations', ['gift_id' => $gift->id, 'fund_id' => $building->id, 'campaign_id' => null, 'amount_cents' => 40_000]);
});

it('splits a gift by shares so that the parts total the gift to the cent', function (int $amountCents, array $shares, array $expected) {
    $donor = Constituent::factory()->create();
    $designations = array_map(fn (int $share) => DesignationData::share(Fund::factory()->create(), $share), $shares);

    $gift = recordGift($donor, $amountCents, designations: $designations);

    expect($gift->designations()->orderBy('id')->pluck('amount_cents')->all())->toBe($expected);
})->with([
    'thirds of 100.00' => [10_000, [1, 1, 1], [3_334, 3_333, 3_333]],
    '60 / 40 of 250.01' => [25_001, [60, 40], [15_001, 10_000]],
    'a share too small to receive a cent is dropped' => [1, [1, 1], [1]],
]);

it('refuses to post a gift whose designations do not total its amount', function (array $amounts, string $message) {
    $donor = Constituent::factory()->create();
    $designations = array_map(fn (int $amountCents) => new DesignationData(Fund::factory()->create(), $amountCents), $amounts);

    $record = fn () => recordGift($donor, 100_000, designations: $designations);

    expect($record)->toThrow(InvariantViolationException::class, $message);
    $this->assertDatabaseCount('gifts', 0);
    $this->assertDatabaseCount('gift_designations', 0);
})->with([
    'designated short' => [[60_000, 30_000], 'its designations total 900.00 USD but the gift amount is 1,000.00 USD.'],
    'designated over' => [[60_000, 40_001], 'its designations total 1,000.01 USD but the gift amount is 1,000.00 USD.'],
    'not designated at all' => [[], 'its designations total 0.00 USD but the gift amount is 1,000.00 USD.'],
]);

it('lets a draft be out of balance while it is being keyed', function () {
    $donor = Constituent::factory()->create();

    $gift = recordGift($donor, 100_000, asDraft: true, designations: [
        new DesignationData(Fund::factory()->create(), 60_000),
        new DesignationData(Fund::factory()->create(), 30_000),
    ]);

    expect($gift->status)->toBe(GiftStatus::Draft)
        ->and((int) $gift->designations()->sum('amount_cents'))->toBe(90_000);
});

it('works out the deductible amount from the benefit the donor received', function (array $details, int $expectedCents) {
    $donor = Constituent::factory()->create();

    $gift = recordGift($donor, 25_000, ...$details);

    expect($gift->tax_deductible_cents)->toBe($expectedCents);
})->with([
    'no benefit: deductible in full' => [[], 25_000],
    'an 80.00 benefit' => [['fairMarketValueCents' => 8_000], 17_000],
    'stated as not deductible' => [['taxDeductibleCents' => 0], 0],
    'stated as partly deductible' => [['fairMarketValueCents' => 8_000, 'taxDeductibleCents' => 10_000], 10_000],
]);

it('refuses a gift that breaks a ledger rule', function (Closure $details, string $message) {
    $donor = Constituent::factory()->create();

    $record = fn () => recordGift($donor, ...[...['amountCents' => 10_000], ...$details($donor)]);

    expect($record)->toThrow(InvariantViolationException::class, $message);
    $this->assertDatabaseCount('gifts', 0);
})->with([
    'a zero amount' => [fn () => ['amountCents' => 0], 'A gift amount must be greater than zero.'],
    'a negative amount' => [fn () => ['amountCents' => -500], 'A gift amount must be greater than zero.'],
    'a reason for reversal on a gift' => [
        fn () => ['reversalReason' => ReversalReason::Refund],
        'A reversal needs a reason, and only a reversal has one.',
    ],
    'a currency that is not an upper-case code' => [
        fn () => ['currency' => 'usd'],
        'The currency must be a three-letter ISO 4217 code in upper case.',
    ],
    'a benefit worth more than the gift' => [
        fn () => ['fairMarketValueCents' => 10_001],
        'The fair market value must be between zero and the gift amount.',
    ],
    'a deductible amount beyond the gift less its benefit' => [
        fn () => ['fairMarketValueCents' => 4_000, 'taxDeductibleCents' => 6_001],
        'The tax-deductible amount must be between zero and the gift amount less the fair market value.',
    ],
    'a stock gift with no description' => [
        fn () => ['paymentMethod' => PaymentMethod::Stock],
        'A stock or in-kind gift needs a description of what was given.',
    ],
    'a processor with no payment identifier' => [
        fn () => ['processor' => 'stripe'],
        'A processor and its payment identifier are recorded together.',
    ],
    'designations that mix amounts and shares' => [
        fn () => ['designations' => [new DesignationData(Fund::factory()->create(), 6_000), DesignationData::share(Fund::factory()->create(), 40)]],
        'Give every designation an amount, or give every designation a share.',
    ],
    'a designation of zero' => [
        fn () => ['designations' => [new DesignationData(Fund::factory()->create(), 10_000), new DesignationData(Fund::factory()->create(), 0)]],
        'Each designation needs an amount that is not zero and has the same sign as the gift.',
    ],
    'a negative designation' => [
        fn () => ['designations' => [new DesignationData(Fund::factory()->create(), 15_000), new DesignationData(Fund::factory()->create(), -5_000)]],
        'Each designation needs an amount that is not zero and has the same sign as the gift.',
    ],
    'a negative share' => [
        fn () => ['designations' => [DesignationData::share(Fund::factory()->create(), 60), DesignationData::share(Fund::factory()->create(), -40)]],
        'A designation share cannot be negative.',
    ],
    'shares that are all zero' => [
        fn () => ['designations' => [DesignationData::share(Fund::factory()->create(), 0), DesignationData::share(Fund::factory()->create(), 0)]],
        'At least one designation share must be more than zero.',
    ],
    'a soft credit to the donor' => [
        fn (Constituent $donor) => ['softCredits' => [new SoftCreditData($donor, SoftCreditType::Other)]],
        'A donor cannot be soft-credited on their own gift.',
    ],
    'two soft credits to one constituent' => [
        function () {
            $credited = Constituent::factory()->create();

            return ['softCredits' => [new SoftCreditData($credited, SoftCreditType::Solicitor), new SoftCreditData($credited, SoftCreditType::Tribute)]];
        },
        'A constituent can hold only one soft credit on a gift.',
    ],
    'a soft credit larger than the gift' => [
        fn () => ['softCredits' => [new SoftCreditData(Constituent::factory()->create(), SoftCreditType::Solicitor, 10_001)]],
        'A soft credit must have the same sign as the gift and be no larger than the gift amount.',
    ],
    'a batch that is closed' => [
        fn () => ['batch' => GiftBatch::factory()->closed()->create()],
        'is not open, so gifts cannot be added to it.',
    ],
    'a batch in another currency' => [
        fn () => ['batch' => GiftBatch::factory()->create(['currency' => 'CAD'])],
        'must be in CAD.',
    ],
    'a pledge in another currency' => [
        fn (Constituent $donor) => ['pledge' => Pledge::factory()->create(['constituent_id' => $donor->id, 'currency' => 'CAD'])],
        "The gift must be in the pledge's currency, CAD.",
    ],
]);

it('records soft credits, for the whole gift unless an amount is given', function () {
    $sponsor = Constituent::factory()->organization()->create();
    $advisor = Constituent::factory()->create();
    $solicitor = Constituent::factory()->create();
    $staff = User::factory()->create();

    $gift = recordGift($sponsor, 500_000, paymentMethod: PaymentMethod::Daf, recordedBy: $staff, softCredits: [
        new SoftCreditData($advisor, SoftCreditType::DafAdvisor),
        new SoftCreditData($solicitor, SoftCreditType::Solicitor, 125_000),
    ]);

    $this->assertDatabaseHas('soft_credits', [
        'gift_id' => $gift->id,
        'constituent_id' => $advisor->id,
        'type' => SoftCreditType::DafAdvisor,
        'amount_cents' => 500_000,
        'created_by' => $staff->id,
    ]);
    $this->assertDatabaseHas('soft_credits', [
        'gift_id' => $gift->id,
        'constituent_id' => $solicitor->id,
        'type' => SoftCreditType::Solicitor,
        'amount_cents' => 125_000,
    ]);
});

it('records a tribute with the gift', function () {
    $donor = Constituent::factory()->create();
    $honoree = Constituent::factory()->create();

    $gift = recordGift($donor, 10_000, tribute: new TributeData(
        TributeType::InMemoryOf,
        'Rosa Morales',
        $honoree,
        notifyeeName: 'The Morales Family',
        notifyeeEmail: 'family@example.org',
    ));

    $this->assertDatabaseHas('gift_tributes', [
        'gift_id' => $gift->id,
        'type' => TributeType::InMemoryOf,
        'honoree_name' => 'Rosa Morales',
        'honoree_constituent_id' => $honoree->id,
        'notifyee_name' => 'The Morales Family',
        'notifyee_email' => 'family@example.org',
    ]);
});

it('records what was given for a non-cash gift', function () {
    $donor = Constituent::factory()->create();

    $gift = recordGift($donor, 1_250_000, paymentMethod: PaymentMethod::Stock, assetDescription: '50 shares of Northfield common stock');

    $this->assertDatabaseHas('gifts', [
        'id' => $gift->id,
        'payment_method' => PaymentMethod::Stock,
        'asset_description' => '50 shares of Northfield common stock',
        'status' => GiftStatus::Posted,
    ]);
});

it('stores the identifiers a gateway issued for a payment', function () {
    $donor = Constituent::factory()->create();

    $gift = recordGift($donor, 5_000, paymentMethod: PaymentMethod::Card, processor: 'stripe', processorPaymentId: 'pi_example_1');

    $this->assertDatabaseHas('gifts', [
        'id' => $gift->id,
        'payment_method' => PaymentMethod::Card,
        'processor' => 'stripe',
        'processor_payment_id' => 'pi_example_1',
    ]);
});

it('takes the anonymity of a gift from the donor unless it is stated', function (bool $donorIsAnonymous, ?bool $stated, bool $expected) {
    $donor = Constituent::factory()->create(['anonymous_donor' => $donorIsAnonymous]);

    $gift = recordGift($donor, 10_000, isAnonymous: $stated);

    expect($gift->is_anonymous)->toBe($expected);
})->with([
    'an anonymous donor' => [true, null, true],
    'a named donor' => [false, null, false],
    'an anonymous donor who wants this gift named' => [true, false, false],
    'a named donor who wants this gift anonymous' => [false, true, true],
]);

it('links an installment from a recurring plan to the plan\'s pledge', function () {
    $pledge = Pledge::factory()->create();
    $plan = RecurringPlan::factory()->create(['constituent_id' => $pledge->constituent_id, 'pledge_id' => $pledge->id]);

    $gift = recordGift($pledge->constituent, 2_500, paymentMethod: PaymentMethod::Card, recurringPlan: $plan);

    $this->assertDatabaseHas('gifts', ['id' => $gift->id, 'recurring_plan_id' => $plan->id, 'pledge_id' => $pledge->id]);
});

it('stores custom fields with the gift', function () {
    $donor = Constituent::factory()->create();

    $gift = recordGift($donor, 10_000, customFields: ['appeal_code' => 'SPRING-26']);

    expect($gift->refresh()->custom_fields)->toBe(['appeal_code' => 'SPRING-26']);
});

it('revises a draft in place, replacing its designations, soft credits, and tribute', function () {
    [$donor, $otherDonor, $credited] = Constituent::factory()->count(3)->create()->all();
    [$firstFund, $secondFund, $thirdFund] = Fund::factory()->count(3)->create()->all();
    $staff = User::factory()->create();
    $draft = recordGift(
        $donor,
        10_000,
        asDraft: true,
        recordedBy: $staff,
        designations: [new DesignationData($firstFund)],
        softCredits: [new SoftCreditData($credited, SoftCreditType::Solicitor)],
        tribute: new TributeData(TributeType::InHonorOf, 'Grace Hopper'),
    );

    $revised = app(RecordGiftAction::class)->revise($draft, new GiftData(
        donor: $otherDonor,
        giftDate: '2026-04-01',
        amountCents: 25_000,
        paymentMethod: PaymentMethod::Cash,
        designations: [new DesignationData($secondFund, 20_000), new DesignationData($thirdFund, 5_000)],
        memo: 'Corrected at the door',
    ));

    expect($revised->id)->toBe($draft->id)
        ->and($revised->only(['donor_id', 'amount_cents', 'tax_deductible_cents', 'payment_method', 'memo', 'status', 'created_by']))->toBe([
            'donor_id' => $otherDonor->id,
            'amount_cents' => 25_000,
            'tax_deductible_cents' => 25_000,
            'payment_method' => PaymentMethod::Cash,
            'memo' => 'Corrected at the door',
            'status' => GiftStatus::Draft,
            'created_by' => $staff->id,
        ])
        ->and($revised->gift_date->toDateString())->toBe('2026-04-01')
        ->and($revised->designations()->orderBy('id')->pluck('amount_cents', 'fund_id')->all())->toBe([$secondFund->id => 20_000, $thirdFund->id => 5_000])
        ->and($revised->softCredits()->count())->toBe(0)
        ->and($revised->tribute()->count())->toBe(0);
});

it('refuses to revise a gift that is posted', function () {
    $donor = Constituent::factory()->create();
    $fund = Fund::factory()->create();
    $posted = recordGift($donor, 10_000, designations: [new DesignationData($fund)]);

    expect(fn () => app(RecordGiftAction::class)->revise($posted, new GiftData(
        donor: $donor,
        giftDate: '2026-04-01',
        amountCents: 99_900,
        paymentMethod: PaymentMethod::Check,
        designations: [new DesignationData($fund)],
    )))->toThrow(InvariantViolationException::class, "Gift {$posted->id} is posted. Reverse or adjust it instead.");

    expect($posted->refresh()->amount_cents)->toBe(10_000);
});

it('holds a revised draft to the same rules as a new gift', function () {
    $donor = Constituent::factory()->create();
    $draft = recordGift($donor, 10_000, asDraft: true);

    expect(fn () => app(RecordGiftAction::class)->revise($draft, new GiftData(
        donor: $donor,
        giftDate: '2026-04-01',
        amountCents: 0,
        paymentMethod: PaymentMethod::Check,
        designations: [new DesignationData(Fund::factory()->create())],
    )))->toThrow(InvariantViolationException::class, 'A gift amount must be greater than zero.');

    expect($draft->refresh()->amount_cents)->toBe(10_000);
});
