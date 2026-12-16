<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Services;

use App\Contracts\Payments\Data\GatewayDonor;
use App\Contracts\Payments\Data\GatewayNotification;
use App\Contracts\Payments\Data\NothingToRecord;
use App\Contracts\Payments\Data\PaymentReturned;
use App\Contracts\Payments\Data\PaymentSucceeded;
use App\Contracts\Payments\Data\WebhookEvent;
use App\Enums\PaymentMethod;
use App\Enums\ReversalReason;
use App\Exceptions\GatewayUnavailableException;
use App\Exceptions\InvariantViolationException;
use App\Models\Gift;
use DonorOS\AuthorizeNet\Actions\CompleteCheckoutAction;
use DonorOS\AuthorizeNet\AuthorizeNetGateway;
use DonorOS\AuthorizeNet\Data\Transaction;
use DonorOS\AuthorizeNet\Models\Checkout;

/**
 * Says what one of Authorize.net's notifications means for the ledger.
 *
 * A notification names a transaction and gives its amount as a JSON
 * number, so nothing in it is used but the transaction's identifier. The
 * transaction is read back from the API, where every amount is text.
 *
 * An Authorize.net account often serves more than DonorOS. A payment is
 * DonorOS's own when its invoice number is the reference of a checkout,
 * and anything else is left alone.
 */
final class EventInterpreter
{
    public const string PAID = 'net.authorize.payment.authcapture.created';

    public const string RELEASED = 'net.authorize.payment.fraud.approved';

    public const string REFUNDED = 'net.authorize.payment.refund.created';

    public const string VOIDED = 'net.authorize.payment.void.created';

    public function __construct(
        private readonly ApiClient $api,
        private readonly Amounts $amounts,
        private readonly CompleteCheckoutAction $complete,
    ) {}

    /**
     * @throws GatewayUnavailableException
     * @throws InvariantViolationException
     */
    public function interpret(WebhookEvent $event): GatewayNotification
    {
        return match ($event->type) {
            self::PAID, self::RELEASED => $this->fromPayment($event),
            self::REFUNDED => $this->fromRefund($event),
            self::VOIDED => $this->fromVoid($event),
            default => new NothingToRecord('DonorOS does not act on this event.'),
        };
    }

    /**
     * A payment that was taken, or one that was held for review and has now
     * been approved.
     */
    private function fromPayment(WebhookEvent $event): GatewayNotification
    {
        $transaction = $this->transaction($event);

        if ($transaction === null) {
            return new NothingToRecord('The notification names no transaction.');
        }

        $checkout = $transaction->isPayment() ? $this->checkoutFor($transaction) : null;

        if ($checkout === null) {
            return new NothingToRecord('DonorOS did not start this payment.');
        }

        if ($transaction->isHeld()) {
            return new NothingToRecord('Authorize.net is holding this payment for review. It is recorded once it is approved.');
        }

        if (! $transaction->wasTaken()) {
            return new NothingToRecord("Authorize.net reports this payment as {$transaction->statusName()}, so there is no gift to record.");
        }

        if (! $transaction->wasPaidByCard) {
            throw new InvariantViolationException(
                "Transaction {$transaction->id} was not paid by card. DonorOS takes cards only through Authorize.net, which does not report a bank payment that is later returned. Record the gift by hand once the payment has settled.",
            );
        }

        $amountCents = $this->amounts->toCents($transaction->settleAmount ?? $transaction->authAmount, $transaction->id);
        $donor = new GatewayDonor(email: $checkout->donorEmail() ?? $transaction->email, name: $transaction->payerName);
        $details = $checkout->details();

        $this->complete->handle($checkout, $transaction->id);

        return new PaymentSucceeded(
            paymentId: $transaction->id,
            amountCents: $amountCents,
            currency: $checkout->currency,
            paidAt: $transaction->submittedAt ?? $event->occurredAt,
            paymentMethod: PaymentMethod::Card,
            donor: $donor,
            fundId: $checkout->fund_id,
            campaignId: $checkout->campaign_id,
            details: $details,
        );
    }

    /**
     * A refund, which names the payment it returns. Each refund is a
     * transaction of its own, for its own amount.
     */
    private function fromRefund(WebhookEvent $event): GatewayNotification
    {
        $transaction = $this->transaction($event);

        if ($transaction === null || ! $transaction->isRefund() || $transaction->refersTo === null) {
            return new NothingToRecord('The refund names no payment that DonorOS could have recorded.');
        }

        if (! $transaction->wasReturned()) {
            return new NothingToRecord("Authorize.net reports this refund as {$transaction->statusName()}, so nothing was returned.");
        }

        $currency = $this->currencyOf($transaction->refersTo);

        if ($currency === null) {
            return new NothingToRecord('No gift is on record for the payment this refund returns.');
        }

        return new PaymentReturned(
            paymentIds: [$transaction->refersTo],
            amountCents: $this->amounts->toCents($transaction->settleAmount ?? $transaction->authAmount, $transaction->id),
            isRunningTotal: false,
            currency: $currency,
            returnedAt: $transaction->submittedAt ?? $event->occurredAt,
            reason: ReversalReason::Refund,
            reference: $transaction->id,
        );
    }

    /**
     * A void, which cancels a payment before it settles, so that the donor
     * is never charged. The whole gift is returned.
     *
     * A refund can be voided too. The ledger only grows, so a reversal that
     * was recorded for it cannot be taken back: a person records the gift
     * again.
     */
    private function fromVoid(WebhookEvent $event): GatewayNotification
    {
        $transaction = $this->transaction($event);

        if ($transaction === null || ! $transaction->isVoided()) {
            return new NothingToRecord('Authorize.net does not report this transaction as voided.');
        }

        $currency = $this->currencyOf($transaction->id);

        if ($currency === null) {
            return new NothingToRecord('Nothing is on record for the transaction that was voided.');
        }

        if ($transaction->isRefund()) {
            throw new InvariantViolationException(
                "Refund {$transaction->id} was voided at Authorize.net after DonorOS recorded it. A reversal cannot be taken back: record the gift again by hand.",
            );
        }

        return new PaymentReturned(
            paymentIds: [$transaction->id],
            amountCents: $this->amounts->toCents($transaction->authAmount, $transaction->id),
            isRunningTotal: false,
            currency: $currency,
            returnedAt: $event->occurredAt,
            reason: ReversalReason::Refund,
            reference: "void_{$transaction->id}",
        );
    }

    /**
     * The transaction a notification names, as Authorize.net reports it now.
     *
     * @throws GatewayUnavailableException
     */
    private function transaction(WebhookEvent $event): ?Transaction
    {
        $id = $event->object['id'] ?? null;

        if (! is_string($id) || preg_match('/^[0-9]{1,20}$/', $id) !== 1) {
            return null;
        }

        $reply = $this->api->ask('getTransactionDetailsRequest', ['transId' => $id]);

        return Transaction::fromReply($reply, (string) config('app.timezone'))
            ?? throw new GatewayUnavailableException('Authorize.net sent a transaction that could not be read. Try again shortly.');
    }

    private function checkoutFor(Transaction $transaction): ?Checkout
    {
        $reference = $transaction->invoiceNumber;

        if ($reference === null || preg_match('/^'.Checkout::REFERENCE_PATTERN.'$/', $reference) !== 1) {
            return null;
        }

        return Checkout::query()->where('reference', $reference)->first();
    }

    /**
     * The currency of the ledger entry recorded for a transaction, which
     * Authorize.net does not repeat. Null when DonorOS recorded none.
     */
    private function currencyOf(string $transactionId): ?string
    {
        $currency = Gift::query()
            ->where('processor', AuthorizeNetGateway::PROVIDER)
            ->where('processor_payment_id', $transactionId)
            ->orderBy('id')
            ->value('currency');

        return is_string($currency) ? $currency : null;
    }
}
