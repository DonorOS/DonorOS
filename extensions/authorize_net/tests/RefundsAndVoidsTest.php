<?php

declare(strict_types=1);

use App\Enums\PaymentMethod;
use App\Enums\ReversalReason;
use App\Enums\WebhookEventStatus;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\PaymentWebhookEvent;
use DonorOS\AuthorizeNet\Services\EventInterpreter;
use DonorOS\AuthorizeNet\Testing\AuthorizeNetEvents;
use DonorOS\AuthorizeNet\Testing\FakeAuthorizeNet;

/*
 * Money that goes back. A refund is a transaction of its own that names the
 * payment it returns, and a void cancels a payment before it settles. Each
 * becomes a reversal, and the gift stays as it was posted.
 */

/**
 * A posted $50.00 card gift from Ada Lovelace that Authorize.net collected
 * as the given transaction.
 */
function authorizeNetGift(string $transactionId = '60123456789'): Gift
{
    return recordGift(
        Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']),
        5_000,
        giftDate: '2026-12-01',
        paymentMethod: PaymentMethod::Card,
        processor: 'authorize_net',
        processorPaymentId: $transactionId,
    );
}

/**
 * The reversals of a gift, oldest first, as amount, reason, and identifier.
 *
 * @return list<array{int, ReversalReason|null, string|null}>
 */
function authorizeNetReversals(Gift $gift): array
{
    return $gift->reversals()->orderBy('id')->get()
        ->map(fn (Gift $reversal): array => [$reversal->amount_cents, $reversal->reversal_reason, $reversal->processor_payment_id])
        ->all();
}

/**
 * A notification about a refund, each under an identifier of its own.
 *
 * @return array<string, mixed>
 */
function refundNotification(string $refundId, int $number = 1): array
{
    return AuthorizeNetEvents::payment(EventInterpreter::REFUNDED, $refundId, notificationId: "0a1b2c3d-0000-4000-8000-00000000000{$number}");
}

beforeEach(function () {
    $this->authorizeNet = FakeAuthorizeNet::install($this);
});

afterEach(function () {
    expect($this->authorizeNet->unprepared())->toBe([]);
});

it('reverses a refunded gift in full and leaves the gift as it was posted', function () {
    $gift = authorizeNetGift();
    $posted = $gift->fresh()->getAttributes();
    $this->authorizeNet->transaction('60123456999', ['type' => 'refundTransaction', 'refTransId' => '60123456789', 'authAmount' => '50.00', 'submitTimeUTC' => '2026-12-09T18:00:00.000Z']);

    $this->authorizeNet->deliver(refundNotification('60123456999'))
        ->assertOk()
        ->assertExactJson(['received' => true, 'status' => 'processed', 'duplicate' => false]);

    $reversal = $gift->reversals()->sole();

    expect($gift->fresh()->getAttributes())->toBe($posted)
        ->and($gift->standingCents())->toBe(0)
        ->and($reversal->only(['amount_cents', 'currency', 'reversal_reason', 'processor', 'processor_payment_id']))->toBe([
            'amount_cents' => -5_000,
            'currency' => 'USD',
            'reversal_reason' => ReversalReason::Refund,
            'processor' => 'authorize_net',
            'processor_payment_id' => '60123456999',
        ])
        ->and($reversal->gift_date->toDateString())->toBe('2026-12-09')
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe("Reversed \$50.00 of gift {$gift->id} from Ada Lovelace: refund.");
});

it('reverses each partial refund for its own amount, once', function () {
    $gift = authorizeNetGift();
    $this->authorizeNet
        ->transaction('60123456991', ['type' => 'refundTransaction', 'refTransId' => '60123456789', 'authAmount' => '12.50'])
        ->transaction('60123456992', ['type' => 'refundTransaction', 'refTransId' => '60123456789', 'authAmount' => '7.25', 'status' => 'refundSettledSuccessfully']);

    $this->authorizeNet->deliver(refundNotification('60123456991', 1))->assertJson(['status' => 'processed']);
    $this->authorizeNet->deliver(refundNotification('60123456991', 1))->assertJson(['duplicate' => true]);
    $this->authorizeNet->deliver(refundNotification('60123456992', 2))->assertJson(['status' => 'processed']);

    // The first refund again, under a notification of its own.
    $this->authorizeNet->deliver(refundNotification('60123456991', 3))->assertJson(['status' => 'skipped']);

    expect(authorizeNetReversals($gift))->toBe([
        [-1_250, ReversalReason::Refund, '60123456991'],
        [-725, ReversalReason::Refund, '60123456992'],
    ])
        ->and($gift->standingCents())->toBe(3_025);
});

it('leaves alone a refund that returns nothing DonorOS recorded', function (array $refund, string $summary) {
    $gift = authorizeNetGift();
    $this->authorizeNet->transaction('60123456999', ['type' => 'refundTransaction', 'authAmount' => '50.00', ...$refund]);

    $this->authorizeNet->deliver(refundNotification('60123456999'))->assertOk()->assertJson(['status' => 'skipped']);

    expect($gift->reversals()->count())->toBe(0)
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe($summary);
})->with([
    'a refund of a payment that is not on record' => [
        ['refTransId' => '60999999999'],
        'No gift is on record for the payment this refund returns.',
    ],
    'a credit that names no payment' => [
        [],
        'The refund names no payment that DonorOS could have recorded.',
    ],
    'a refund that was declined' => [
        ['refTransId' => '60123456789', 'status' => 'declined', 'responseCode' => '2'],
        'Authorize.net reports this refund as declined, so nothing was returned.',
    ],
    'a refund that has since been voided' => [
        ['refTransId' => '60123456789', 'status' => 'voided'],
        'Authorize.net reports this refund as voided, so nothing was returned.',
    ],
]);

it('reverses a voided payment in full, under an identifier of its own', function () {
    $this->travelTo('2026-12-16 16:00:00');
    $gift = authorizeNetGift();
    $this->authorizeNet->transaction('60123456789', ['status' => 'voided', 'authAmount' => '50.00', 'settleAmount' => '0.00']);
    $notification = AuthorizeNetEvents::payment(EventInterpreter::VOIDED, '60123456789');

    $this->authorizeNet->deliver($notification)->assertOk()->assertJson(['status' => 'processed']);
    $this->authorizeNet->deliver($notification)->assertJson(['duplicate' => true]);
    $this->authorizeNet->deliver(AuthorizeNetEvents::payment(EventInterpreter::VOIDED, '60123456789', notificationId: '0a1b2c3d-0000-4000-8000-000000000002'))
        ->assertJson(['status' => 'skipped']);

    expect(authorizeNetReversals($gift))->toBe([[-5_000, ReversalReason::Refund, 'void_60123456789']])
        ->and($gift->standingCents())->toBe(0)
        ->and($gift->reversals()->sole()->gift_date->toDateString())->toBe('2026-12-16');
});

it('has nothing to reverse for a void of something it never recorded', function (array $transaction, string $summary) {
    $gift = authorizeNetGift('60123450000');
    $this->authorizeNet->transaction('60123456789', $transaction);

    $this->authorizeNet->deliver(AuthorizeNetEvents::payment(EventInterpreter::VOIDED, '60123456789'))->assertOk()->assertJson(['status' => 'skipped']);

    expect($gift->reversals()->count())->toBe(0)
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe($summary);
})->with([
    'a payment that is not on record' => [
        ['status' => 'voided'],
        'Nothing is on record for the transaction that was voided.',
    ],
    'a transaction Authorize.net does not report as voided' => [
        ['status' => 'capturedPendingSettlement'],
        'Authorize.net does not report this transaction as voided.',
    ],
    'a refund that was voided before it was recorded' => [
        ['type' => 'refundTransaction', 'refTransId' => '60123450000', 'status' => 'voided'],
        'Nothing is on record for the transaction that was voided.',
    ],
]);

it('cannot take back a reversal when its refund is voided, and tells staff to record the gift again', function () {
    $gift = authorizeNetGift();
    $this->authorizeNet->transaction('60123456999', ['type' => 'refundTransaction', 'refTransId' => '60123456789', 'authAmount' => '50.00']);
    $this->authorizeNet->deliver(refundNotification('60123456999'))->assertJson(['status' => 'processed']);

    $this->authorizeNet->transaction('60123456999', ['status' => 'voided']);

    $this->authorizeNet->deliver(AuthorizeNetEvents::payment(EventInterpreter::VOIDED, '60123456999', notificationId: '0a1b2c3d-0000-4000-8000-000000000002'))
        ->assertOk()
        ->assertJson(['received' => true, 'status' => 'failed']);

    $event = PaymentWebhookEvent::query()->where('type', EventInterpreter::VOIDED)->sole();

    expect($event->status)->toBe(WebhookEventStatus::Failed)
        ->and($event->error)->toBe('Refund 60123456999 was voided at Authorize.net after DonorOS recorded it. A reversal cannot be taken back: record the gift again by hand.')
        ->and(authorizeNetReversals($gift))->toBe([[-5_000, ReversalReason::Refund, '60123456999']]);
});
