<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Services;

use App\Enums\RecurringFrequency;
use App\Exceptions\GatewayUnavailableException;
use Carbon\CarbonImmutable;
use DonorOS\AuthorizeNet\Data\Reply;
use DonorOS\AuthorizeNet\Data\StartedSubscription;
use DonorOS\AuthorizeNet\Data\Transaction;
use DonorOS\AuthorizeNet\Models\Checkout;

/**
 * Starts the subscription behind a recurring gift, once its first payment
 * has been taken.
 *
 * Authorize.net's payment page takes one payment. Authorize.net then keeps
 * the card that paid it as a customer profile, made from the transaction,
 * and a subscription charges that profile from one interval later. DonorOS
 * holds the identifiers of both and nothing of the card.
 *
 * Every step is safe to repeat. The profile is kept under the checkout's
 * reference and looked for there before one is made, and a subscription
 * the profile already has is used. An event that is worked again starts
 * nothing twice, whatever became of the first attempt.
 */
final class SubscriptionStarter
{
    /**
     * How many charges a subscription with no end is given, which is how
     * Authorize.net is told that it has none.
     */
    public const int NO_END = 9999;

    private const string DUPLICATE_SUBSCRIPTION = 'E00012';

    private const string DUPLICATE_PROFILE = 'E00039';

    private const string NOT_FOUND = 'E00040';

    public function __construct(
        private readonly ApiClient $api,
        private readonly Amounts $amounts,
        private readonly Schedule $schedule,
    ) {}

    /**
     * @param  CarbonImmutable  $paidAt  When the first payment was taken, where the organization is.
     *
     * @throws GatewayUnavailableException
     */
    public function start(Checkout $checkout, Transaction $transaction, RecurringFrequency $frequency, CarbonImmutable $paidAt): StartedSubscription
    {
        $profile = $this->find($checkout) ?? $this->keepCard($checkout, $transaction);
        $startsOn = $this->schedule->after($paidAt->startOfDay(), $frequency);

        return new StartedSubscription(
            subscriptionId: $profile['subscriptions'][0] ?? $this->subscribe($checkout, $frequency, $startsOn, $profile['customer'], $profile['payment']),
            customerProfileId: $profile['customer'],
            paymentProfileId: $profile['payment'],
            startsOn: $startsOn,
        );
    }

    /**
     * The customer profile kept under the checkout's reference. Null when
     * there is none yet.
     *
     * @return array{customer: string, payment: string, subscriptions: list<string>}|null
     */
    private function find(Checkout $checkout): ?array
    {
        $reply = $this->api->send('getCustomerProfileRequest', ['merchantCustomerId' => $checkout->reference]);

        if ($reply->refusedAs(self::NOT_FOUND)) {
            return null;
        }

        if (! $reply->isOk()) {
            throw $this->api->refusal($reply);
        }

        return $this->profile(
            $reply->text('profile.customerProfileId'),
            $reply->text('profile.paymentProfiles.customerPaymentProfileId'),
            $reply->texts('subscriptionIds.subscriptionId'),
        );
    }

    /**
     * Have Authorize.net keep the card that paid the transaction, under the
     * checkout's reference.
     *
     * @return array{customer: string, payment: string, subscriptions: list<string>}
     */
    private function keepCard(Checkout $checkout, Transaction $transaction): array
    {
        $reply = $this->api->send('createCustomerProfileFromTransactionRequest', [
            'transId' => $transaction->id,
            'customer' => [
                'merchantCustomerId' => $checkout->reference,
                'description' => mb_substr($checkout->description, 0, 255),
                'email' => $checkout->donorEmail() ?? $transaction->email,
            ],
        ]);

        if ($reply->refusedAs(self::DUPLICATE_PROFILE)) {
            return $this->find($checkout) ?? throw $this->api->refusal($reply);
        }

        if (! $reply->isOk()) {
            throw $this->api->refusal($reply);
        }

        return $this->profile(
            $reply->text('customerProfileId'),
            $reply->texts('customerPaymentProfileIdList.numericString')[0] ?? null,
            [],
        );
    }

    /**
     * @throws GatewayUnavailableException
     */
    private function subscribe(Checkout $checkout, RecurringFrequency $frequency, CarbonImmutable $startsOn, string $customerProfileId, string $paymentProfileId): string
    {
        $reply = $this->api->send('ARBCreateSubscriptionRequest', [
            'subscription' => [
                'name' => mb_substr($checkout->description, 0, 50),
                'paymentSchedule' => [
                    'interval' => $this->schedule->interval($frequency),
                    'startDate' => $startsOn->toDateString(),
                    'totalOccurrences' => self::NO_END,
                ],
                'amount' => $this->amounts->toDecimal($checkout->amount_cents),
                'order' => [
                    'invoiceNumber' => $checkout->reference,
                    'description' => mb_substr($checkout->description, 0, 255),
                ],
                'profile' => [
                    'customerProfileId' => $customerProfileId,
                    'customerPaymentProfileId' => $paymentProfileId,
                ],
            ],
        ]);

        // A profile that was only just made may not be known to recurring
        // billing yet. Authorize.net sends the payment again three minutes
        // after an error, and the subscription is started then.
        if ($reply->refusedAs(self::NOT_FOUND)) {
            throw new GatewayUnavailableException(
                'Authorize.net has not finished keeping the donor\'s card, so the recurring gift could not be started yet. It is started when Authorize.net sends the payment again.',
            );
        }

        if ($reply->refusedAs(self::DUPLICATE_SUBSCRIPTION)) {
            return $this->find($checkout)['subscriptions'][0] ?? throw $this->api->refusal($reply);
        }

        if (! $reply->isOk()) {
            throw $this->api->refusal($reply);
        }

        return $this->identifier($reply)
            ?? throw new GatewayUnavailableException('Authorize.net did not say which subscription it started. Try again shortly.');
    }

    /**
     * @param  list<string>  $subscriptions
     * @return array{customer: string, payment: string, subscriptions: list<string>}
     */
    private function profile(?string $customer, ?string $payment, array $subscriptions): array
    {
        if (! $this->isIdentifier($customer) || ! $this->isIdentifier($payment)) {
            throw new GatewayUnavailableException('Authorize.net did not say where it kept the donor\'s card. Try again shortly.');
        }

        return [
            'customer' => $customer,
            'payment' => $payment,
            'subscriptions' => array_values(array_filter($subscriptions, $this->isIdentifier(...))),
        ];
    }

    private function identifier(Reply $reply): ?string
    {
        $id = $reply->text('subscriptionId');

        return $this->isIdentifier($id) ? $id : null;
    }

    /**
     * @phpstan-assert-if-true string $id
     */
    private function isIdentifier(?string $id): bool
    {
        return $id !== null && preg_match('/^[0-9]{1,20}$/', $id) === 1;
    }
}
