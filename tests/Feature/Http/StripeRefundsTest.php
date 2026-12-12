<?php

declare(strict_types=1);

use App\Actions\Gifts\AdjustGiftAction;
use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\GiftStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReversalReason;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\PaymentWebhookEvent;
use Tests\Fixtures\FakeStripe;
use Tests\Fixtures\StripeEvents;

/**
 * A posted $50.00 card gift from Ada Lovelace that Stripe collected,
 * recorded under the given identifier.
 */
function stripeGift(string $paymentId = 'pi_1'): Gift
{
    return recordGift(
        Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']),
        5_000,
        giftDate: '2026-12-01',
        paymentMethod: PaymentMethod::Card,
        processor: 'stripe',
        processorPaymentId: $paymentId,
    );
}

/**
 * Connect Stripe with a payment that paid no invoice, which is what a
 * refund of a one-time gift asks about.
 */
function stripeWithNoInvoice(): FakeStripe
{
    return connectStripe()->respondWithList('GET /v1/invoice_payments');
}

/**
 * The reversals of a gift, oldest first, as amount, reason, and identifier.
 *
 * @return list<array{int, ReversalReason|null, string|null}>
 */
function reversalsOf(Gift $gift): array
{
    return $gift->reversals()->orderBy('id')->get()
        ->map(fn (Gift $reversal): array => [$reversal->amount_cents, $reversal->reversal_reason, $reversal->processor_payment_id])
        ->all();
}

it('reverses a refunded gift in full and leaves the gift as it was posted', function () {
    stripeWithNoInvoice();
    $gift = stripeGift();
    $posted = $gift->fresh()->getAttributes();

    stripeSends('charge.refunded', StripeEvents::charge(['amount_refunded' => 5_000, 'refunded' => true]))
        ->assertOk()
        ->assertExactJson(['received' => true, 'status' => 'processed', 'duplicate' => false]);

    $reversal = $gift->reversals()->sole();

    expect($reversal->status)->toBe(GiftStatus::Posted)
        ->and($reversal->amount_cents)->toBe(-5_000)
        ->and($reversal->reversal_reason)->toBe(ReversalReason::Refund)
        ->and($reversal->gift_date->toDateString())->toBe('2026-12-10')
        ->and($reversal->donor_id)->toBe($gift->donor_id)
        ->and($reversal->processor)->toBe('stripe')
        ->and($reversal->processor_payment_id)->toBe('ch_1:refunded:5000')
        ->and($gift->fresh()->getAttributes())->toBe($posted)
        ->and($gift->fresh()->standingCents())->toBe(0)
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe("Reversed \$50.00 of gift {$gift->id} from Ada Lovelace: refund.");
});

it('reverses only the part that was refunded', function () {
    stripeWithNoInvoice();
    $gift = stripeGift();

    stripeSends('charge.refunded', StripeEvents::charge(['amount_refunded' => 2_000]))->assertJson(['status' => 'processed']);

    expect(reversalsOf($gift))->toBe([[-2_000, ReversalReason::Refund, 'ch_1:refunded:2000']])
        ->and($gift->fresh()->standingCents())->toBe(3_000);
});

it('reverses the difference when a second refund brings the total up', function () {
    stripeWithNoInvoice();
    $gift = stripeGift();

    stripeSends('charge.refunded', StripeEvents::charge(['amount_refunded' => 2_000]), 'evt_1')->assertJson(['status' => 'processed']);
    stripeSends('charge.refunded', StripeEvents::charge(['amount_refunded' => 5_000, 'refunded' => true]), 'evt_2')->assertJson(['status' => 'processed']);

    expect(reversalsOf($gift))->toBe([
        [-2_000, ReversalReason::Refund, 'ch_1:refunded:2000'],
        [-3_000, ReversalReason::Refund, 'ch_1:refunded:5000'],
    ])->and($gift->fresh()->standingCents())->toBe(0);
});

it('reverses a refund once however often it is reported', function () {
    stripeWithNoInvoice();
    $gift = stripeGift();
    $charge = StripeEvents::charge(['amount_refunded' => 2_000]);

    stripeSends('charge.refunded', $charge, 'evt_1')->assertJson(['status' => 'processed']);
    stripeSends('charge.refunded', $charge, 'evt_1')->assertJson(['duplicate' => true]);

    stripeSends('charge.refunded', $charge, 'evt_2')
        ->assertExactJson(['received' => true, 'status' => 'skipped', 'duplicate' => false]);

    expect(reversalsOf($gift))->toHaveCount(1)
        ->and($gift->fresh()->standingCents())->toBe(3_000)
        ->and(PaymentWebhookEvent::query()->where('external_event_id', 'evt_2')->sole()->summary)->toBe('Already recorded.');
});

it('does not reverse again a refund that was already entered by hand', function () {
    stripeWithNoInvoice();
    $gift = stripeGift();
    app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, 2_000, '2026-12-09');

    stripeSends('charge.refunded', StripeEvents::charge(['amount_refunded' => 2_000]))
        ->assertExactJson(['received' => true, 'status' => 'skipped', 'duplicate' => false]);

    expect(reversalsOf($gift))->toBe([[-2_000, ReversalReason::Refund, null]])
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe('The ledger already shows this amount as returned.');
});

it('reverses the installment that a refunded subscription charge paid', function () {
    $stripe = connectStripe()->respondWithList('GET /v1/invoice_payments', ['id' => 'inpay_1', 'invoice' => 'in_1']);
    $installment = stripeGift('in_1');

    stripeSends('charge.refunded', StripeEvents::charge(['payment_intent' => 'pi_9', 'amount_refunded' => 5_000]))
        ->assertJson(['status' => 'processed']);

    expect(reversalsOf($installment))->toBe([[-5_000, ReversalReason::Refund, 'ch_1:refunded:5000']])
        ->and($stripe->requests[0]['params']['payment'])->toBe(['type' => 'payment_intent', 'payment_intent' => 'pi_9']);
});

it('reverses the corrected entry, and no more than stands, when the gift was adjusted', function () {
    stripeWithNoInvoice();
    $gift = stripeGift();
    $corrected = app(AdjustGiftAction::class)->handle($gift, ['amountCents' => 4_000]);

    stripeSends('charge.refunded', StripeEvents::charge(['amount_refunded' => 5_000, 'refunded' => true]))
        ->assertJson(['status' => 'processed']);

    expect(reversalsOf($corrected))->toBe([[-4_000, ReversalReason::Refund, 'ch_1:refunded:5000']])
        ->and($corrected->fresh()->standingCents())->toBe(0)
        ->and($gift->reversals()->where('reversal_reason', ReversalReason::Refund)->count())->toBe(0);
});

it('leaves a refund it has no standing gift for', function (Closure $arrange, string $reason) {
    stripeWithNoInvoice();
    $arrange();
    $entries = Gift::query()->count();

    stripeSends('charge.refunded', StripeEvents::charge(['amount_refunded' => 5_000]))
        ->assertExactJson(['received' => true, 'status' => 'skipped', 'duplicate' => false]);

    expect(Gift::query()->count())->toBe($entries)
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe($reason);
})->with([
    'a payment that was never recorded' => [fn () => stripeGift('pi_other'), 'No gift is on record for this payment.'],
    'a gift already reversed in full' => [
        fn () => app(ReverseGiftAction::class)->handle(stripeGift(), ReversalReason::EntryError, null, '2026-12-05'),
        'The gift for this payment is already reversed in full.',
    ],
    'a draft that is not posted yet' => [
        fn () => recordGift(Constituent::factory()->create(), 5_000, asDraft: true, processor: 'stripe', processorPaymentId: 'pi_1'),
        'No gift is on record for this payment.',
    ],
]);

it('leaves a charge that reports nothing refunded', function () {
    connectStripe();
    $gift = stripeGift();

    stripeSends('charge.refunded', StripeEvents::charge(['amount_refunded' => 0]))
        ->assertExactJson(['received' => true, 'status' => 'skipped', 'duplicate' => false]);

    expect(reversalsOf($gift))->toBe([]);
});

it('reverses a gift as a chargeback when a dispute takes the funds', function () {
    stripeWithNoInvoice();
    $gift = stripeGift();

    stripeSends('charge.dispute.funds_withdrawn', StripeEvents::dispute())
        ->assertOk()
        ->assertExactJson(['received' => true, 'status' => 'processed', 'duplicate' => false]);

    expect(reversalsOf($gift))->toBe([[-5_000, ReversalReason::Chargeback, 'dp_1']])
        ->and($gift->fresh()->standingCents())->toBe(0)
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe("Reversed \$50.00 of gift {$gift->id} from Ada Lovelace: chargeback.");
});

it('reverses what is left when a dispute follows a partial refund', function () {
    stripeWithNoInvoice();
    $gift = stripeGift();

    stripeSends('charge.refunded', StripeEvents::charge(['amount_refunded' => 2_000]), 'evt_1')->assertJson(['status' => 'processed']);
    stripeSends('charge.dispute.funds_withdrawn', StripeEvents::dispute(), 'evt_2')->assertJson(['status' => 'processed']);

    expect(reversalsOf($gift))->toBe([
        [-2_000, ReversalReason::Refund, 'ch_1:refunded:2000'],
        [-3_000, ReversalReason::Chargeback, 'dp_1'],
    ]);
});

it('only notes it when disputed funds are returned', function () {
    stripeWithNoInvoice();
    $gift = stripeGift();
    stripeSends('charge.dispute.funds_withdrawn', StripeEvents::dispute(), 'evt_1')->assertJson(['status' => 'processed']);

    stripeSends('charge.dispute.funds_reinstated', StripeEvents::dispute(['status' => 'won']), 'evt_2')
        ->assertExactJson(['received' => true, 'status' => 'skipped', 'duplicate' => false]);

    expect(reversalsOf($gift))->toHaveCount(1)
        ->and(PaymentWebhookEvent::query()->where('external_event_id', 'evt_2')->sole()->summary)
        ->toBe('The disputed funds were returned. Record the gift again if it should stand.');
});
