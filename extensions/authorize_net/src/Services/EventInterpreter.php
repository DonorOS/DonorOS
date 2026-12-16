<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Services;

use App\Contracts\Payments\Data\GatewayDonor;
use App\Contracts\Payments\Data\GatewayNotification;
use App\Contracts\Payments\Data\InstallmentFailed;
use App\Contracts\Payments\Data\InstallmentPaid;
use App\Contracts\Payments\Data\NothingToRecord;
use App\Contracts\Payments\Data\PaymentReturned;
use App\Contracts\Payments\Data\PaymentSucceeded;
use App\Contracts\Payments\Data\SubscriptionChanged;
use App\Contracts\Payments\Data\WebhookEvent;
use App\Enums\PaymentMethod;
use App\Enums\RecurringFrequency;
use App\Enums\RecurringPlanStatus;
use App\Enums\ReversalReason;
use App\Exceptions\GatewayUnavailableException;
use App\Exceptions\InvariantViolationException;
use App\Models\Gift;
use Carbon\CarbonImmutable;
use DonorOS\AuthorizeNet\Actions\CompleteCheckoutAction;
use DonorOS\AuthorizeNet\AuthorizeNetGateway;
use DonorOS\AuthorizeNet\Data\StartedSubscription;
use DonorOS\AuthorizeNet\Data\Subscription;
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
 * DonorOS's own when its invoice number is the reference of a checkout, or
 * it is a charge of a subscription a checkout started, and anything else is
 * left alone.
 *
 * A recurring gift is a first payment on Authorize.net's page and then a
 * subscription, which is started here when that payment is reported. Each
 * of its charges is a payment that names the subscription. Authorize.net
 * does not try a charge again once it has failed.
 */
final class EventInterpreter
{
    public const string PAID = 'net.authorize.payment.authcapture.created';

    public const string RELEASED = 'net.authorize.payment.fraud.approved';

    public const string REFUNDED = 'net.authorize.payment.refund.created';

    public const string VOIDED = 'net.authorize.payment.void.created';

    public const string SUSPENDED = 'net.authorize.customer.subscription.suspended';

    public const string TERMINATED = 'net.authorize.customer.subscription.terminated';

    public const string CANCELLED = 'net.authorize.customer.subscription.cancelled';

    public const string UPDATED = 'net.authorize.customer.subscription.updated';

    public function __construct(
        private readonly ApiClient $api,
        private readonly Amounts $amounts,
        private readonly CompleteCheckoutAction $complete,
        private readonly SubscriptionStarter $subscriptions,
        private readonly Schedule $schedule,
        private readonly FailureReasons $reasons,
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
            self::SUSPENDED, self::TERMINATED, self::CANCELLED, self::UPDATED => $this->fromSubscription($event),
            default => new NothingToRecord('DonorOS does not act on this event.'),
        };
    }

    /**
     * A payment that was taken, or one that was held for review and has now
     * been approved. A charge of a subscription that failed is reported too.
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

        $paidAt = $transaction->submittedAt ?? $event->occurredAt;

        if (! $transaction->wasTaken()) {
            // Only a charge the subscription made is the plan's to answer
            // for. A card that is declined on the payment page is the
            // donor's to try again.
            return $checkout->isRecurring() && $transaction->subscriptionId !== null && $transaction->hasFailed()
                ? new InstallmentFailed(
                    paymentId: $transaction->id,
                    subscriptionId: $transaction->subscriptionId,
                    attemptCount: 1,
                    failedAt: $paidAt,
                    nextAttemptAt: null,
                    reason: $this->reasons->for($transaction->reasonCode),
                )
                : new NothingToRecord("Authorize.net reports this payment as {$transaction->statusName()}, so there is no gift to record.");
        }

        if (! $transaction->wasPaidByCard) {
            throw new InvariantViolationException(
                "Transaction {$transaction->id} was not paid by card. DonorOS takes cards only through Authorize.net, which does not report a bank payment that is later returned. Record the gift by hand once the payment has settled.",
            );
        }

        $amountCents = $this->amounts->toCents($transaction->settleAmount ?? $transaction->authAmount, $transaction->id);

        if ($checkout->frequency !== null) {
            return $this->installment($checkout, $checkout->frequency, $transaction, $amountCents, $paidAt);
        }

        $donor = new GatewayDonor(email: $checkout->donorEmail() ?? $transaction->email, name: $transaction->payerName);
        $details = $checkout->details();

        $this->complete->handle($checkout, $transaction->id);

        return new PaymentSucceeded(
            paymentId: $transaction->id,
            amountCents: $amountCents,
            currency: $checkout->currency,
            paidAt: $paidAt,
            paymentMethod: PaymentMethod::Card,
            donor: $donor,
            fundId: $checkout->fund_id,
            campaignId: $checkout->campaign_id,
            details: $details,
        );
    }

    /**
     * One paid charge of a recurring gift: the first, which the donor made
     * on Authorize.net's page and which starts the subscription, or a later
     * one the subscription made.
     *
     * The checkout is read again under a lock, so that two notifications of
     * one payment cannot both start a subscription.
     */
    private function installment(Checkout $checkout, RecurringFrequency $frequency, Transaction $transaction, int $amountCents, CarbonImmutable $paidAt): InstallmentPaid
    {
        $checkout = Checkout::query()->whereKey($checkout->getKey())->lockForUpdate()->firstOrFail();
        $known = $transaction->subscriptionId ?? $checkout->subscription_id;

        $subscription = match (true) {
            $known === null => $this->subscriptions->start($checkout, $transaction, $frequency, $paidAt),
            $checkout->subscription_id === null => new StartedSubscription($known),
            default => null,
        };

        $email = $checkout->donorEmail() ?? $transaction->email;
        $details = $checkout->details();
        $checkout = $this->complete->handle($checkout, $transaction->id, $subscription);

        return new InstallmentPaid(
            paymentId: $transaction->id,
            subscriptionId: $known ?? (string) $checkout->subscription_id,
            amountCents: $amountCents,
            currency: $checkout->currency,
            paidAt: $paidAt,
            donor: new GatewayDonor(customerId: $checkout->customer_profile_id, email: $email, name: $transaction->payerName),
            frequency: $frequency,
            paymentMethod: PaymentMethod::Card,
            nextChargeOn: $this->nextCharge($checkout, $transaction, $frequency, $paidAt),
            fundId: $checkout->fund_id,
            campaignId: $checkout->campaign_id,
            details: $details,
        );
    }

    /**
     * The day of the charge after this one. A subscription's charges are
     * counted from the day of its first, which is one interval after the
     * payment the donor made, so the first payment is followed by that day
     * and the subscription's own charges by the days after it.
     */
    private function nextCharge(Checkout $checkout, Transaction $transaction, RecurringFrequency $frequency, CarbonImmutable $paidAt): CarbonImmutable
    {
        $startsOn = $checkout->subscription_starts_on;

        return match (true) {
            $startsOn === null => $this->schedule->after($paidAt->startOfDay(), $frequency),
            $transaction->subscriptionId === null => $startsOn,
            default => $this->schedule->after($startsOn, $frequency, max(1, $transaction->paymentNumber ?? 1)),
        };
    }

    /**
     * A subscription that Authorize.net has suspended or ended, or that
     * someone has changed there.
     *
     * Authorize.net suspends a subscription whose first charge fails, and
     * ends one that is still suspended when its next charge falls due.
     * Neither can be told from a reading taken later, so each event is
     * taken at its word. A change is read back for its amount and schedule.
     */
    private function fromSubscription(WebhookEvent $event): GatewayNotification
    {
        $id = $event->object['id'] ?? null;

        if (! is_string($id) || preg_match('/^[0-9]{1,20}$/', $id) !== 1) {
            return new NothingToRecord('The notification names no subscription.');
        }

        if (! Checkout::query()->where('subscription_id', $id)->exists()) {
            return new NothingToRecord('DonorOS did not start this subscription.');
        }

        return match ($event->type) {
            self::CANCELLED, self::TERMINATED => new SubscriptionChanged($id, RecurringPlanStatus::Canceled, canceledAt: $event->occurredAt),
            self::SUSPENDED => new SubscriptionChanged($id, RecurringPlanStatus::Failed),
            default => $this->fromChange($id, $event),
        };
    }

    /**
     * A subscription that was changed at Authorize.net: its amount and how
     * often it charges follow into the plan. Whether it is charging is left
     * to the events that say so, unless it has ended.
     */
    private function fromChange(string $id, WebhookEvent $event): GatewayNotification
    {
        $subscription = Subscription::fromReply($this->api->ask('ARBGetSubscriptionRequest', ['subscriptionId' => $id]), $id)
            ?? throw new GatewayUnavailableException('Authorize.net sent a subscription that could not be read. Try again shortly.');

        if ($subscription->hasEnded()) {
            return new SubscriptionChanged($id, RecurringPlanStatus::Canceled, canceledAt: $event->occurredAt);
        }

        return new SubscriptionChanged(
            subscriptionId: $id,
            amountCents: $subscription->amount === null ? null : $this->amounts->ofSubscription($subscription->amount, $id),
            frequency: $this->schedule->frequency($subscription->intervalLength, $subscription->intervalUnit),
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

    /**
     * The checkout a payment belongs to: the one whose subscription made
     * the charge, or the one whose reference is its invoice number.
     */
    private function checkoutFor(Transaction $transaction): ?Checkout
    {
        $checkout = $transaction->subscriptionId === null
            ? null
            : Checkout::query()->where('subscription_id', $transaction->subscriptionId)->first();

        if ($checkout !== null) {
            return $checkout;
        }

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
