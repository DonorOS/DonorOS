<?php

declare(strict_types=1);

use App\Actions\Gifts\AdjustGiftAction;
use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\Data\TributeData;
use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\GiftEntryType;
use App\Enums\GiftStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReversalReason;
use App\Enums\SoftCreditType;
use App\Enums\TributeType;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\User;
use App\Services\Giving\Data\Period;
use App\Services\Giving\GivingSummaryService;
use App\Services\Giving\RevenueService;

it('corrects an amount with a reversal and a replacement that net to the right figure', function () {
    $this->travelTo('2026-08-03 09:00:00');
    $donor = Constituent::factory()->create();
    $staff = User::factory()->create();
    $miskeyed = recordGift($donor, 50_000, giftDate: '2026-06-01', paymentMethod: PaymentMethod::Cash);

    $corrected = app(AdjustGiftAction::class)->handle($miskeyed, ['amountCents' => 5_000], $staff, 'Keyed as 500.00, was 50.00');

    $this->assertDatabaseCount('gifts', 3);
    $this->assertDatabaseHas('gifts', [
        'id' => $miskeyed->id,
        'entry_type' => GiftEntryType::Gift,
        'amount_cents' => 50_000,
        'gift_date' => '2026-06-01',
    ]);
    $this->assertDatabaseHas('gifts', [
        'entry_type' => GiftEntryType::Reversal,
        'status' => GiftStatus::Posted,
        'reverses_gift_id' => $miskeyed->id,
        'reversal_reason' => ReversalReason::EntryError,
        'amount_cents' => -50_000,
        'gift_date' => '2026-06-01',
        'memo' => 'Keyed as 500.00, was 50.00',
        'posted_by' => $staff->id,
    ]);
    $this->assertDatabaseHas('gifts', [
        'id' => $corrected->id,
        'entry_type' => GiftEntryType::Gift,
        'status' => GiftStatus::Posted,
        'replaces_gift_id' => $miskeyed->id,
        'donor_id' => $donor->id,
        'amount_cents' => 5_000,
        'tax_deductible_cents' => 5_000,
        'gift_date' => '2026-06-01',
        'payment_method' => PaymentMethod::Cash,
        'posted_by' => $staff->id,
    ]);
    expect(app(RevenueService::class)->total(Period::allTime())->all())->toBe(['USD' => 5_000])
        ->and(app(RevenueService::class)->giftCount(Period::allTime()))->toBe(1);
});

it('splits a corrected amount across the original funds in the original proportions', function () {
    $general = Fund::factory()->create();
    $building = Fund::factory()->create();
    $gift = recordGift(Constituent::factory()->create(), 100_000, designations: [
        new DesignationData($general, 60_000),
        new DesignationData($building, 40_000),
    ]);

    $corrected = app(AdjustGiftAction::class)->handle($gift, ['amountCents' => 50_000]);

    expect($corrected->designations()->pluck('amount_cents', 'fund_id')->all())->toBe([
        $general->id => 30_000,
        $building->id => 20_000,
    ]);
    expect(app(RevenueService::class)->byFund(Period::allTime())->pluck('revenueCents', 'fundId')->all())->toBe([
        $general->id => 30_000,
        $building->id => 20_000,
    ]);
});

it('moves a gift to the right donor without changing revenue', function () {
    $wrongDonor = Constituent::factory()->create();
    $rightDonor = Constituent::factory()->create();
    $gift = recordGift($wrongDonor, 25_000);

    $corrected = app(AdjustGiftAction::class)->handle($gift, ['donor' => $rightDonor]);

    $summaries = app(GivingSummaryService::class);
    expect($corrected->donor_id)->toBe($rightDonor->id)
        ->and($gift->refresh()->donor_id)->toBe($wrongDonor->id)
        ->and($summaries->forConstituent($wrongDonor)->get('USD')->hardCreditCents)->toBe(0)
        ->and($summaries->forConstituent($rightDonor)->get('USD')->hardCreditCents)->toBe(25_000)
        ->and(app(RevenueService::class)->total(Period::allTime())->all())->toBe(['USD' => 25_000]);
});

it('moves a gift to the right fund', function () {
    $wrongFund = Fund::factory()->create();
    $rightFund = Fund::factory()->create();
    $gift = recordGift(Constituent::factory()->create(), 25_000, designations: [new DesignationData($wrongFund)]);

    app(AdjustGiftAction::class)->handle($gift, ['designations' => [new DesignationData($rightFund)]]);

    expect(app(RevenueService::class)->byFund(Period::allTime())->pluck('revenueCents', 'fundId')->all())->toBe([
        $wrongFund->id => 0,
        $rightFund->id => 25_000,
    ]);
});

it('corrects the gift date and dates the reversal back to the original', function () {
    $gift = recordGift(Constituent::factory()->create(), 25_000, giftDate: '2026-12-31');

    $corrected = app(AdjustGiftAction::class)->handle($gift, ['giftDate' => '2027-01-02']);

    expect($corrected->gift_date->format('Y-m-d'))->toBe('2027-01-02')
        ->and($gift->reversals()->sole()->gift_date->format('Y-m-d'))->toBe('2026-12-31')
        ->and(app(RevenueService::class)->total(Period::year(2026))->all())->toBe(['USD' => 0])
        ->and(app(RevenueService::class)->total(Period::year(2027))->all())->toBe(['USD' => 25_000]);
});

it('carries the details of the original over to the replacement', function () {
    $donor = Constituent::factory()->create();
    $gift = recordGift(
        $donor,
        25_000,
        paymentMethod: PaymentMethod::Card,
        processor: 'stripe',
        processorPaymentId: 'pi_example_1',
        isAnonymous: true,
        customFields: ['appeal_code' => 'SPRING-26'],
        tribute: new TributeData(TributeType::InHonorOf, 'Rosa Morales', notifyeeEmail: 'family@example.org'),
    );

    $corrected = app(AdjustGiftAction::class)->handle($gift, ['giftDate' => '2026-03-16']);

    $this->assertDatabaseHas('gifts', [
        'id' => $corrected->id,
        'payment_method' => PaymentMethod::Card,
        'processor' => 'stripe',
        'processor_payment_id' => 'pi_example_1',
        'is_anonymous' => true,
    ]);
    $this->assertDatabaseHas('gift_tributes', [
        'gift_id' => $corrected->id,
        'type' => TributeType::InHonorOf,
        'honoree_name' => 'Rosa Morales',
        'notifyee_email' => 'family@example.org',
    ]);
    expect($corrected->refresh()->custom_fields)->toBe(['appeal_code' => 'SPRING-26']);
});

it('leaves a corrected gift acknowledged when the original was acknowledged before it was imported', function () {
    $gift = recordGift(Constituent::factory()->create(), 25_000, acknowledgedElsewhere: true);

    $corrected = app(AdjustGiftAction::class)->handle($gift, ['giftDate' => '2026-03-16']);

    expect($corrected->refresh()->acknowledged_elsewhere)->toBeTrue()
        ->and(Gift::query()->unacknowledged()->count())->toBe(0);
});

it('keeps the rule the original used for the deductible amount', function (array $original, array $changes, int $expectedCents) {
    $gift = recordGift(Constituent::factory()->create(), 25_000, ...$original);

    $corrected = app(AdjustGiftAction::class)->handle($gift, $changes);

    expect($corrected->tax_deductible_cents)->toBe($expectedCents);
})->with([
    'deductible in full' => [[], ['amountCents' => 30_000], 30_000],
    'deductible after a benefit' => [['fairMarketValueCents' => 8_000], ['amountCents' => 30_000], 22_000],
    'a corrected benefit' => [['fairMarketValueCents' => 8_000], ['fairMarketValueCents' => 10_000], 15_000],
    'not deductible' => [['taxDeductibleCents' => 0], ['amountCents' => 30_000], 0],
    'stated for the corrected gift' => [['taxDeductibleCents' => 12_000], ['amountCents' => 30_000, 'taxDeductibleCents' => 14_000], 14_000],
]);

it('asks for the deductible amount when it cannot be carried over', function () {
    $gift = recordGift(Constituent::factory()->create(), 25_000, taxDeductibleCents: 12_000);

    $adjust = fn () => app(AdjustGiftAction::class)->handle($gift, ['amountCents' => 30_000]);

    expect($adjust)->toThrow(InvariantViolationException::class, 'State the tax-deductible amount of the corrected gift.');
    $this->assertDatabaseCount('gifts', 1);
});

it('carries soft credits over to the corrected gift', function () {
    $advisor = Constituent::factory()->create();
    $solicitor = Constituent::factory()->create();
    $gift = recordGift(Constituent::factory()->organization()->create(), 100_000, softCredits: [
        new SoftCreditData($advisor, SoftCreditType::DafAdvisor),
        new SoftCreditData($solicitor, SoftCreditType::Solicitor, 60_000),
    ]);

    $corrected = app(AdjustGiftAction::class)->handle($gift, ['amountCents' => 50_000]);

    expect($corrected->softCredits()->pluck('amount_cents', 'constituent_id')->all())->toBe([
        $advisor->id => 50_000,
        $solicitor->id => 50_000,
    ]);
    $summaries = app(GivingSummaryService::class);
    expect($summaries->forConstituent($advisor)->get('USD')->softCreditCents)->toBe(50_000)
        ->and($summaries->forConstituent($solicitor)->get('USD')->softCreditCents)->toBe(50_000);
});

it('drops a soft credit to the person who turns out to be the donor', function () {
    $advisor = Constituent::factory()->create();
    $gift = recordGift(Constituent::factory()->organization()->create(), 100_000, softCredits: [
        new SoftCreditData($advisor, SoftCreditType::DafAdvisor),
    ]);

    $corrected = app(AdjustGiftAction::class)->handle($gift, ['donor' => $advisor]);

    $summary = app(GivingSummaryService::class)->forConstituent($advisor)->get('USD');
    expect($corrected->softCredits()->count())->toBe(0)
        ->and($summary->hardCreditCents)->toBe(100_000)
        ->and($summary->softCreditCents)->toBe(0);
});

it('rebooks only what remains of a gift that was partly refunded', function () {
    $wrongDonor = Constituent::factory()->create();
    $rightDonor = Constituent::factory()->create();
    $gift = recordGift($wrongDonor, 10_000);
    app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, 4_000);

    $corrected = app(AdjustGiftAction::class)->handle($gift, ['donor' => $rightDonor]);

    $summaries = app(GivingSummaryService::class);
    expect($corrected->amount_cents)->toBe(6_000)
        ->and($summaries->forConstituent($wrongDonor)->get('USD')->hardCreditCents)->toBe(0)
        ->and($summaries->forConstituent($rightDonor)->get('USD')->hardCreditCents)->toBe(6_000)
        ->and(app(RevenueService::class)->total(Period::allTime())->all())->toBe(['USD' => 6_000]);
});

it('refuses an entry it cannot adjust', function (Closure $entry, string $message) {
    $adjust = fn () => app(AdjustGiftAction::class)->handle($entry(), ['giftDate' => '2026-03-16']);

    expect($adjust)->toThrow(InvariantViolationException::class, $message);
})->with([
    'a draft' => [
        fn () => recordGift(Constituent::factory()->create(), 10_000, asDraft: true),
        'Only a posted gift can be adjusted.',
    ],
    'a reversal' => [
        fn () => app(ReverseGiftAction::class)->handle(recordGift(Constituent::factory()->create(), 10_000), ReversalReason::Refund, 1_000),
        'Only a posted gift can be adjusted.',
    ],
    'a gift that was already replaced' => [
        function () {
            $gift = recordGift(Constituent::factory()->create(), 10_000);
            app(AdjustGiftAction::class)->handle($gift, ['amountCents' => 9_000]);

            return $gift;
        },
        'has already been replaced by a corrected entry.',
    ],
    'a gift that was reversed in full' => [
        function () {
            $gift = recordGift(Constituent::factory()->create(), 10_000);
            app(ReverseGiftAction::class)->handle($gift, ReversalReason::ReturnedPayment);

            return $gift;
        },
        'has already been reversed in full.',
    ],
]);

it('records nothing when the corrected gift is not valid', function () {
    $gift = recordGift(Constituent::factory()->create(), 10_000);

    $adjust = fn () => app(AdjustGiftAction::class)->handle($gift, ['amountCents' => 0]);

    expect($adjust)->toThrow(InvariantViolationException::class, 'A gift amount must be greater than zero.');
    $this->assertDatabaseCount('gifts', 1);
    expect(Gift::query()->posted()->sum('amount_cents'))->toEqual(10_000);
});

it('lets a replacement be corrected in turn', function () {
    $gift = recordGift(Constituent::factory()->create(), 50_000);
    $firstCorrection = app(AdjustGiftAction::class)->handle($gift, ['amountCents' => 5_000]);

    $secondCorrection = app(AdjustGiftAction::class)->handle($firstCorrection, ['amountCents' => 5_500]);

    expect($secondCorrection->replaces_gift_id)->toBe($firstCorrection->id)
        ->and(app(RevenueService::class)->total(Period::allTime())->all())->toBe(['USD' => 5_500])
        ->and(app(RevenueService::class)->giftCount(Period::allTime()))->toBe(1);
});
