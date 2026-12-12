<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\GiftEntryType;
use App\Enums\GiftStatus;
use App\Enums\PaymentMethod;
use App\Enums\PledgeStatus;
use App\Enums\ReversalReason;
use App\Enums\SoftCreditType;
use App\Exceptions\InvariantViolationException;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\Pledge;
use App\Models\User;
use App\Services\Giving\Data\Period;
use App\Services\Giving\RevenueService;

it('reverses a gift in full with a negative entry that points at it', function () {
    $donor = Constituent::factory()->create();
    $fund = Fund::factory()->create();
    $campaign = Campaign::factory()->create();
    $staff = User::factory()->create();
    $gift = recordGift($donor, 25_000, paymentMethod: PaymentMethod::Cash, designations: [new DesignationData($fund, campaign: $campaign)]);

    $reversal = app(ReverseGiftAction::class)->handle($gift, ReversalReason::ReturnedPayment, memo: 'Bank returned the payment', reversedBy: $staff);

    $this->assertDatabaseHas('gifts', [
        'id' => $reversal->id,
        'entry_type' => GiftEntryType::Reversal,
        'status' => GiftStatus::Posted,
        'donor_id' => $donor->id,
        'amount_cents' => -25_000,
        'tax_deductible_cents' => -25_000,
        'payment_method' => PaymentMethod::Cash,
        'reverses_gift_id' => $gift->id,
        'reversal_reason' => ReversalReason::ReturnedPayment,
        'memo' => 'Bank returned the payment',
        'created_by' => $staff->id,
        'posted_by' => $staff->id,
    ]);
    $this->assertDatabaseHas('gift_designations', [
        'gift_id' => $reversal->id,
        'fund_id' => $fund->id,
        'campaign_id' => $campaign->id,
        'amount_cents' => -25_000,
    ]);
    expect(app(RevenueService::class)->total(Period::allTime())->all())->toBe(['USD' => 0]);
});

it('leaves the gift it reverses exactly as it was', function () {
    $gift = recordGift(Constituent::factory()->create(), 25_000);
    $before = $gift->refresh()->getAttributes();

    app(ReverseGiftAction::class)->handle($gift, ReversalReason::EntryError);

    expect($gift->refresh()->getAttributes())->toBe($before);
});

it('dates a reversal by its reason', function (ReversalReason $reason, string $expectedDate) {
    $this->travelTo('2026-09-10 14:00:00');
    $gift = recordGift(Constituent::factory()->create(), 25_000, giftDate: '2026-06-01');

    $reversal = app(ReverseGiftAction::class)->handle($gift, $reason);

    expect($reversal->gift_date->format('Y-m-d'))->toBe($expectedDate);
})->with([
    'an entry error, back to the gift date' => [ReversalReason::EntryError, '2026-06-01'],
    'a refund, today' => [ReversalReason::Refund, '2026-09-10'],
    'a returned payment, today' => [ReversalReason::ReturnedPayment, '2026-09-10'],
    'a chargeback, today' => [ReversalReason::Chargeback, '2026-09-10'],
]);

it('dates a reversal on the day it is given', function () {
    $gift = recordGift(Constituent::factory()->create(), 25_000, giftDate: '2026-06-01');

    $reversal = app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, reversedOn: '2026-07-20');

    expect($reversal->gift_date->format('Y-m-d'))->toBe('2026-07-20');
});

it('shares a partial refund across the designations, and nets every fund to zero when the rest is refunded', function () {
    $general = Fund::factory()->create();
    $building = Fund::factory()->create();
    $gift = recordGift(Constituent::factory()->create(), 10_000, designations: [
        DesignationData::share($general, 2),
        DesignationData::share($building, 1),
    ]);

    $first = app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, 4_000);
    $second = app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund);

    expect($gift->designations()->orderBy('id')->pluck('amount_cents')->all())->toBe([6_667, 3_333])
        ->and($first->designations()->orderBy('id')->pluck('amount_cents')->all())->toBe([-2_667, -1_333])
        ->and($second->amount_cents)->toBe(-6_000)
        ->and($second->designations()->orderBy('id')->pluck('amount_cents')->all())->toBe([-4_000, -2_000])
        ->and(app(RevenueService::class)->byFund(Period::allTime())->pluck('revenueCents', 'fundId')->all())->toBe([
            $general->id => 0,
            $building->id => 0,
        ]);
});

it('reverses the benefit and the deductible amount in proportion', function () {
    $gift = recordGift(Constituent::factory()->create(), 25_000, fairMarketValueCents: 8_000);

    $first = app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, 10_000);
    $second = app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund);

    expect([$first->amount_cents, $first->fair_market_value_cents, $first->tax_deductible_cents])->toBe([-10_000, -3_200, -6_800])
        ->and([$second->amount_cents, $second->fair_market_value_cents, $second->tax_deductible_cents])->toBe([-15_000, -4_800, -10_200]);
});

it('reverses nothing deductible for a gift that was not deductible', function () {
    $gift = recordGift(Constituent::factory()->create(), 500_000, taxDeductibleCents: 0);

    $reversal = app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, 200_000);

    expect([$reversal->amount_cents, $reversal->fair_market_value_cents, $reversal->tax_deductible_cents])->toBe([-200_000, 0, 0]);
});

it('reverses soft credits in the same proportion as the gift', function () {
    $advisor = Constituent::factory()->create();
    $solicitor = Constituent::factory()->create();
    $gift = recordGift(Constituent::factory()->organization()->create(), 10_000, softCredits: [
        new SoftCreditData($advisor, SoftCreditType::DafAdvisor),
        new SoftCreditData($solicitor, SoftCreditType::Solicitor, 2_500),
    ]);

    $first = app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, 4_000);
    $second = app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund);

    expect($first->softCredits()->pluck('amount_cents', 'constituent_id')->all())->toBe([
        $advisor->id => -4_000,
        $solicitor->id => -1_000,
    ]);
    expect($second->softCredits()->pluck('amount_cents', 'constituent_id')->all())->toBe([
        $advisor->id => -6_000,
        $solicitor->id => -1_500,
    ]);
    $this->assertDatabaseHas('soft_credits', ['gift_id' => $first->id, 'constituent_id' => $advisor->id, 'type' => SoftCreditType::DafAdvisor]);
});

it('refuses to reverse more than remains of a gift', function () {
    $gift = recordGift(Constituent::factory()->create(), 10_000);
    app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, 4_000);

    $reverse = fn () => app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, 7_000);

    expect($reverse)->toThrow(
        InvariantViolationException::class,
        "Gift {$gift->id} cannot be reversed by 70.00 USD: only 60.00 USD of it remains.",
    );
    $this->assertDatabaseCount('gifts', 2);
});

it('refuses a reversal it cannot record', function (Closure $gift, ReversalReason $reason, ?int $amountCents, string $message) {
    $reverse = fn () => app(ReverseGiftAction::class)->handle($gift(), $reason, $amountCents);

    expect($reverse)->toThrow(InvariantViolationException::class, $message);
})->with([
    'a draft' => [
        fn () => recordGift(Constituent::factory()->create(), 10_000, asDraft: true),
        ReversalReason::EntryError, null, 'Only a posted gift can be reversed.',
    ],
    'a reversal' => [
        fn () => app(ReverseGiftAction::class)->handle(recordGift(Constituent::factory()->create(), 10_000), ReversalReason::Refund, 1_000),
        ReversalReason::EntryError, null, 'Only a posted gift can be reversed.',
    ],
    'a gift already reversed in full' => [
        function () {
            $gift = recordGift(Constituent::factory()->create(), 10_000);
            app(ReverseGiftAction::class)->handle($gift, ReversalReason::Chargeback);

            return $gift;
        },
        ReversalReason::Refund, null, 'has already been reversed in full.',
    ],
    'part of a gift for a reason other than a refund' => [
        fn () => recordGift(Constituent::factory()->create(), 10_000),
        ReversalReason::Chargeback, 4_000, 'Only a refund can reverse part of a gift.',
    ],
    'an amount of zero' => [
        fn () => recordGift(Constituent::factory()->create(), 10_000),
        ReversalReason::Refund, 0, 'cannot be reversed by 0.00 USD',
    ],
]);

it('reopens a fulfilled pledge when its installment is reversed', function () {
    $pledge = Pledge::factory()->create(['total_cents' => 10_000]);
    $gift = recordGift($pledge->constituent, 10_000, pledge: $pledge);

    $reversal = app(ReverseGiftAction::class)->handle($gift, ReversalReason::ReturnedPayment);

    expect($reversal->pledge_id)->toBe($pledge->id);
    $this->assertDatabaseHas('pledges', ['id' => $pledge->id, 'status' => PledgeStatus::Active]);
});

it('stores the identifier the gateway issued for a refund', function () {
    $gift = recordGift(Constituent::factory()->create(), 20_000, paymentMethod: PaymentMethod::Card, processor: 'stripe', processorPaymentId: 'pi_example_1');

    $refund = app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, 5_000, processor: 'stripe', processorPaymentId: 're_example_1');

    $this->assertDatabaseHas('gifts', [
        'id' => $refund->id,
        'payment_method' => PaymentMethod::Card,
        'processor' => 'stripe',
        'processor_payment_id' => 're_example_1',
    ]);
});

it('keeps a reversal as anonymous as the gift it reverses', function () {
    $gift = recordGift(Constituent::factory()->create(), 10_000, isAnonymous: true);

    $reversal = app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund);

    expect($reversal->is_anonymous)->toBeTrue()
        ->and(Gift::query()->posted()->sum('amount_cents'))->toEqual(0);
});
