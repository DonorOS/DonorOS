<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Payments\Data\CheckoutRequest;
use App\Contracts\Payments\Data\CheckoutSession;
use App\Contracts\Payments\Data\ConnectionCheck;
use App\Contracts\Payments\Data\ConnectionSettings;
use App\Contracts\Payments\Data\FeeSchedule;
use App\Contracts\Payments\Data\GatewayDonor;
use App\Contracts\Payments\Data\GatewayNotification;
use App\Contracts\Payments\Data\GivingDetails;
use App\Contracts\Payments\Data\GivingLink;
use App\Contracts\Payments\Data\GivingLinkRequest;
use App\Contracts\Payments\Data\InstallmentFailed;
use App\Contracts\Payments\Data\InstallmentPaid;
use App\Contracts\Payments\Data\NothingToRecord;
use App\Contracts\Payments\Data\PaymentReturned;
use App\Contracts\Payments\Data\PaymentSucceeded;
use App\Contracts\Payments\Data\SubscriptionChanged;
use App\Contracts\Payments\Data\WebhookEvent;
use App\Contracts\Payments\PaymentGateway;
use App\Enums\GatewayMode;
use App\Enums\PaymentMethod;
use App\Enums\RecurringFrequency;
use App\Enums\RecurringPlanStatus;
use App\Enums\ReversalReason;
use App\Exceptions\GatewayUnavailableException;
use App\Exceptions\InvalidWebhookException;
use Carbon\CarbonImmutable;
use Closure;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\AuthenticationException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;
use Stripe\WebhookSignature;

/**
 * Stripe, as a payment gateway.
 *
 * Each kind of payment is recorded from one event, so that no payment is
 * recorded twice: a Checkout payment from its session, a subscription
 * charge from its invoice, and any other payment from its payment intent.
 * A payment intent does not say whether a session or an invoice owns it,
 * so that is asked of Stripe. Nothing else is asked for that an event
 * already carries.
 *
 * How a payment was made is read from the charge that settled it. A
 * session or an invoice lists the methods it allowed, not the one the donor
 * used, so Stripe is asked for the charge unless they are all of one kind.
 *
 * Events are read as plain arrays, in whichever API version the account
 * sends them, so both the current and the earlier shapes of an invoice are
 * understood.
 */
final class StripePaymentGateway implements PaymentGateway
{
    public const string PROVIDER = 'stripe';

    /**
     * Bank debits, which DonorOS records as ACH.
     */
    private const array BANK_DEBITS = ['us_bank_account', 'ach_debit', 'sepa_debit', 'acss_debit', 'bacs_debit', 'au_becs_debit'];

    /**
     * The subscription events that change a recurring plan.
     */
    private const array SUBSCRIPTION_EVENTS = [
        'customer.subscription.updated',
        'customer.subscription.deleted',
        'customer.subscription.paused',
        'customer.subscription.resumed',
    ];

    /**
     * Why a charge failed, in this driver's words, by the decline code or
     * error code Stripe gives. A code that is not here is "The payment was
     * declined". A card reported lost or stolen is said to be declined and
     * nothing more.
     */
    private const array DECLINE_REASONS = [
        'insufficient_funds' => 'Insufficient funds',
        'expired_card' => 'The card has expired',
        'card_declined' => 'The card was declined',
        'generic_decline' => 'The card was declined',
        'do_not_honor' => 'The card was declined',
        'transaction_not_allowed' => 'The card was declined',
        'card_not_supported' => 'The card was declined',
        'restricted_card' => 'The card was declined',
        'lost_card' => 'The card was declined',
        'stolen_card' => 'The card was declined',
        'pickup_card' => 'The card was declined',
        'fraudulent' => 'The card was declined',
        'card_velocity_exceeded' => 'The card has reached its limit',
        'withdrawal_count_limit_exceeded' => 'The card has reached its limit',
        'incorrect_cvc' => 'The card details were not accepted',
        'invalid_cvc' => 'The card details were not accepted',
        'incorrect_number' => 'The card details were not accepted',
        'invalid_number' => 'The card details were not accepted',
        'invalid_expiry_month' => 'The card details were not accepted',
        'invalid_expiry_year' => 'The card details were not accepted',
        'incorrect_zip' => 'The card details were not accepted',
        'authentication_required' => 'The bank asked the donor to confirm the payment',
        'payment_intent_authentication_failure' => 'The bank asked the donor to confirm the payment',
        'processing_error' => 'The bank could not process the payment',
        'issuer_not_available' => 'The bank could not process the payment',
        'try_again_later' => 'The bank could not process the payment',
        'reenter_transaction' => 'The bank could not process the payment',
        'account_closed' => 'The bank account is closed',
        'no_account' => 'The bank account could not be found',
        'debit_not_authorized' => 'The bank refused the debit',
    ];

    /**
     * @param  int  $feeBasisPoints  Stripe's share of a card payment, in hundredths of a percent.
     * @param  int  $feeFixedCents  Stripe's fixed charge for a card payment.
     */
    public function __construct(
        private readonly ?string $secret,
        private readonly ?string $webhookSecret,
        private readonly int $feeBasisPoints = 290,
        private readonly int $feeFixedCents = 30,
    ) {}

    public function provider(): string
    {
        return self::PROVIDER;
    }

    public function label(): string
    {
        return 'Stripe';
    }

    public function mode(): GatewayMode
    {
        $secret = trim((string) $this->secret);

        return match (true) {
            $secret === '' => GatewayMode::NotConfigured,
            str_contains($secret, '_test_') => GatewayMode::Test,
            default => GatewayMode::Live,
        };
    }

    public function signatureHeader(): string
    {
        return 'Stripe-Signature';
    }

    public function handledEvents(): array
    {
        return [
            'checkout.session.completed',
            'checkout.session.async_payment_succeeded',
            'payment_intent.succeeded',
            'invoice.paid',
            'invoice.payment_failed',
            ...self::SUBSCRIPTION_EVENTS,
            'charge.refunded',
            'charge.dispute.funds_withdrawn',
            'charge.dispute.funds_reinstated',
        ];
    }

    public function canVerifyWebhooks(): bool
    {
        return filled($this->webhookSecret);
    }

    public function verifyWebhook(string $payload, ?string $signature): WebhookEvent
    {
        if (! $this->canVerifyWebhooks()) {
            throw new GatewayUnavailableException('The Stripe webhook signing secret is not set.');
        }

        try {
            WebhookSignature::verifyHeader($payload, (string) $signature, (string) $this->webhookSecret, 300);
        } catch (SignatureVerificationException $exception) {
            throw new InvalidWebhookException('The webhook signature could not be verified.', previous: $exception);
        }

        $event = json_decode($payload, true);

        return $this->event(is_array($event) ? $event : [], hash('sha256', $payload));
    }

    public function retrieveEvent(string $eventId): WebhookEvent
    {
        $event = $this->ask(fn (StripeClient $stripe): array => $stripe->events->retrieve($eventId)->toArray());

        return $this->event($event, hash('sha256', (string) json_encode($event)));
    }

    public function interpret(WebhookEvent $event): GatewayNotification
    {
        return match (true) {
            in_array($event->type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true) => $this->fromCheckoutSession($event),
            $event->type === 'payment_intent.succeeded' => $this->fromPaymentIntent($event),
            $event->type === 'invoice.paid' => $this->fromPaidInvoice($event),
            $event->type === 'invoice.payment_failed' => $this->fromFailedInvoice($event),
            in_array($event->type, self::SUBSCRIPTION_EVENTS, true) => $this->fromSubscription($event),
            $event->type === 'charge.refunded' => $this->fromRefundedCharge($event),
            $event->type === 'charge.dispute.funds_withdrawn' => $this->fromDispute($event),
            $event->type === 'charge.dispute.funds_reinstated' => new NothingToRecord('The disputed funds were returned. Record the gift again if it should stand.'),
            default => new NothingToRecord('DonorOS does not act on this event.'),
        };
    }

    public function testConnection(): ConnectionCheck
    {
        $mode = $this->mode();

        if (! $mode->isConfigured()) {
            return new ConnectionCheck(false, 'Stripe is not configured yet. Set STRIPE_SECRET in the environment.');
        }

        try {
            $this->client()->balance->retrieve();
        } catch (AuthenticationException) {
            return new ConnectionCheck(false, 'Stripe did not accept the secret key. Check STRIPE_SECRET.');
        } catch (ApiConnectionException) {
            return new ConnectionCheck(false, 'Stripe could not be reached. Check the network and try again.');
        } catch (ApiErrorException $exception) {
            return new ConnectionCheck(false, "Stripe returned an error: {$exception->getMessage()}");
        }

        return new ConnectionCheck(true, $this->canVerifyWebhooks()
            ? 'Connected to Stripe in '.($mode === GatewayMode::Test ? 'test' : 'live').' mode.'
            : 'Connected to Stripe, but webhooks cannot be verified until STRIPE_WEBHOOK_SECRET is set.');
    }

    public function connectionSettings(): ConnectionSettings
    {
        return new ConnectionSettings(['STRIPE_SECRET', 'STRIPE_WEBHOOK_SECRET'], 'STRIPE_WEBHOOK_SECRET');
    }

    public function createGivingLink(GivingLinkRequest $request): GivingLink
    {
        $metadata = ['fund_id' => (string) $request->fund->id];

        if ($request->campaign !== null) {
            $metadata['campaign_id'] = (string) $request->campaign->id;
        }

        $price = [
            'currency' => strtolower($request->currency),
            'unit_amount' => $request->amountCents,
            'product_data' => ['name' => "Gift to {$request->fund->name}"],
        ];

        $parameters = ['metadata' => $metadata];

        // The metadata is set where each kind of payment will carry it: on
        // the payment itself, or on the subscription and so on its invoices.
        if ($request->frequency === null) {
            $parameters['submit_type'] = 'donate';
            $parameters['payment_intent_data'] = ['metadata' => $metadata];
        } else {
            $parameters['subscription_data'] = ['metadata' => $metadata];
            $price['recurring'] = $this->recurring($request->frequency);
        }

        $parameters['line_items'] = [['quantity' => 1, 'price_data' => $price]];

        $link = $this->ask(fn (StripeClient $stripe): array => $stripe->paymentLinks->create($parameters)->toArray());

        return new GivingLink((string) ($link['id'] ?? ''), (string) ($link['url'] ?? ''));
    }

    public function startCheckout(CheckoutRequest $request): CheckoutSession
    {
        $metadata = [
            'fund_id' => (string) $request->fund->id,
            ...($request->campaign === null ? [] : ['campaign_id' => (string) $request->campaign->id]),
            ...$request->details->toMetadata(),
        ];

        $price = [
            'currency' => strtolower($request->currency),
            'unit_amount' => $request->amountCents,
            'product_data' => ['name' => $request->description],
        ];

        $parameters = [
            'mode' => $request->frequency === null ? 'payment' : 'subscription',
            'success_url' => $request->successUrl,
            'cancel_url' => $request->cancelUrl,
            'customer_email' => $request->donorEmail,
            'metadata' => $metadata,
        ];

        // As with a giving link, the metadata is set where each kind of
        // payment will carry it.
        if ($request->frequency === null) {
            $parameters['submit_type'] = 'donate';
            $parameters['payment_intent_data'] = ['metadata' => $metadata];
        } else {
            $parameters['subscription_data'] = ['metadata' => $metadata];
            $price['recurring'] = $this->recurring($request->frequency);
        }

        $parameters['line_items'] = [['quantity' => 1, 'price_data' => $price]];

        $session = $this->ask(fn (StripeClient $stripe): array => $stripe->checkout->sessions->create($parameters)->toArray());
        $url = $this->text($session['url'] ?? null);

        if ($url === null) {
            throw new GatewayUnavailableException('Stripe did not return a payment page. Try again shortly.');
        }

        return new CheckoutSession((string) ($session['id'] ?? ''), $url);
    }

    public function feeSchedule(): FeeSchedule
    {
        return new FeeSchedule(max(0, $this->feeBasisPoints), max(0, $this->feeFixedCents));
    }

    /**
     * A Checkout payment. One made by card is paid when the session
     * completes. One made by bank debit completes first and is paid days
     * later, which a second event reports.
     */
    private function fromCheckoutSession(WebhookEvent $event): GatewayNotification
    {
        $session = $event->object;
        $paymentId = $this->id($session['payment_intent'] ?? null);

        if (($session['mode'] ?? null) === 'subscription') {
            return new NothingToRecord('A new subscription. Its gifts are recorded from its invoices.');
        }

        if (($session['mode'] ?? null) !== 'payment' || $paymentId === null) {
            return new NothingToRecord('No payment was taken.');
        }

        if (($session['payment_status'] ?? null) !== 'paid') {
            return new NothingToRecord('Waiting for the payment to clear.');
        }

        $allowed = $this->types($session['payment_method_types'] ?? null);
        $clearedLater = $event->type === 'checkout.session.async_payment_succeeded' && array_intersect($allowed, self::BANK_DEBITS) !== [];

        return new PaymentSucceeded(
            paymentId: $paymentId,
            amountCents: (int) ($session['amount_total'] ?? 0),
            currency: $this->currency($session),
            paidAt: $event->occurredAt,
            // Without a charge to read, only a payment that cleared days
            // later is taken for a bank debit.
            paymentMethod: $this->methodUsed($session['payment_intent'] ?? null, null, $allowed)
                ?? ($clearedLater ? PaymentMethod::Ach : PaymentMethod::Card),
            donor: new GatewayDonor(
                customerId: $this->id($session['customer'] ?? null),
                email: $this->text(data_get($session, 'customer_details.email') ?? ($session['customer_email'] ?? null)),
                name: $this->text(data_get($session, 'customer_details.name')),
            ),
            fundId: $this->metadataId($session, 'fund_id'),
            campaignId: $this->metadataId($session, 'campaign_id'),
            references: $this->references($session['id'] ?? null, $session['invoice'] ?? null),
            details: GivingDetails::fromMetadata((array) ($session['metadata'] ?? [])),
        );
    }

    /**
     * A payment made outside Checkout and outside a subscription. Stripe is
     * asked whether a session or a subscription invoice owns the payment,
     * and those are left to their own events.
     */
    private function fromPaymentIntent(WebhookEvent $event): GatewayNotification
    {
        $intent = $event->object;
        $paymentId = (string) ($intent['id'] ?? '');

        $session = $this->first(fn (StripeClient $stripe): array => $stripe->checkout->sessions
            ->all(['payment_intent' => $paymentId, 'limit' => 1])
            ->toArray());

        if ($session !== null) {
            return new NothingToRecord('A Checkout payment. It is recorded from its session.');
        }

        $invoice = $this->invoicePaidBy($paymentId, withInvoice: true);

        if (is_array($invoice) && $this->subscriptionOf($invoice) !== null) {
            return new NothingToRecord('A subscription payment. It is recorded from its invoice.');
        }

        $invoice = is_array($invoice) ? $invoice : [];
        $charge = $this->chargeOf($intent);
        $customerId = $this->id($intent['customer'] ?? null) ?? $this->id($invoice['customer'] ?? null);
        $email = $this->text($intent['receipt_email'] ?? null)
            ?? $this->text(data_get($charge, 'billing_details.email'))
            ?? $this->text($invoice['customer_email'] ?? null);
        $name = $this->text(data_get($charge, 'billing_details.name')) ?? $this->text($invoice['customer_name'] ?? null);

        if ($email === null && $customerId !== null) {
            $customer = $this->ask(fn (StripeClient $stripe): array => $stripe->customers->retrieve($customerId)->toArray());
            $email = $this->text($customer['email'] ?? null);
            $name ??= $this->text($customer['name'] ?? null);
        }

        return new PaymentSucceeded(
            paymentId: $paymentId,
            amountCents: (int) ($intent['amount_received'] ?? $intent['amount'] ?? 0),
            currency: $this->currency($intent),
            paidAt: $event->occurredAt,
            paymentMethod: $this->paymentMethod($this->text(data_get($charge, 'payment_method_details.type'))),
            donor: new GatewayDonor($customerId, $email, $name),
            fundId: $this->metadataId($intent, 'fund_id') ?? $this->metadataId($invoice, 'fund_id'),
            campaignId: $this->metadataId($intent, 'campaign_id') ?? $this->metadataId($invoice, 'campaign_id'),
            references: $this->references($charge['id'] ?? null, $invoice['id'] ?? null),
        );
    }

    /**
     * One paid charge of a subscription.
     */
    private function fromPaidInvoice(WebhookEvent $event): GatewayNotification
    {
        $invoice = $event->object;
        $subscriptionId = $this->subscriptionOf($invoice);
        $amountCents = (int) ($invoice['amount_paid'] ?? 0);

        if ($subscriptionId === null) {
            return new NothingToRecord('Not a subscription invoice. A one-time payment is recorded from the payment itself.');
        }

        if ($amountCents <= 0) {
            return new NothingToRecord('No payment was taken.');
        }

        $line = (array) data_get($invoice, 'lines.data.0', []);
        $periodEnd = data_get($line, 'period.end');
        $paidAt = data_get($invoice, 'status_transitions.paid_at');
        $metadata = [
            ...(array) (data_get($invoice, 'parent.subscription_details.metadata') ?? data_get($invoice, 'subscription_details.metadata') ?? []),
            ...(array) ($invoice['metadata'] ?? []),
        ];
        $method = $this->methodOfInvoice($invoice);

        return new InstallmentPaid(
            paymentId: (string) ($invoice['id'] ?? ''),
            subscriptionId: $subscriptionId,
            amountCents: $amountCents,
            currency: $this->currency($invoice),
            paidAt: is_int($paidAt) ? $this->at($paidAt) : $event->occurredAt,
            donor: new GatewayDonor(
                customerId: $this->id($invoice['customer'] ?? null),
                email: $this->text($invoice['customer_email'] ?? null),
                name: $this->text($invoice['customer_name'] ?? null),
            ),
            frequency: $this->frequencyOfLine($line),
            paymentMethod: $method,
            nextChargeOn: is_int($periodEnd) ? $this->at($periodEnd) : null,
            fundId: $this->metadataId(['metadata' => $metadata], 'fund_id'),
            campaignId: $this->metadataId(['metadata' => $metadata], 'campaign_id'),
            references: $this->references(
                $invoice['payment_intent'] ?? data_get($invoice, 'payments.data.0.payment.payment_intent'),
                $invoice['charge'] ?? data_get($invoice, 'payments.data.0.payment.charge'),
            ),
            details: GivingDetails::fromMetadata($metadata),
            paymentMethodExpiresOn: $method === PaymentMethod::Card ? $this->cardExpiryOf($subscriptionId) : null,
        );
    }

    private function fromFailedInvoice(WebhookEvent $event): GatewayNotification
    {
        $invoice = $event->object;
        $subscriptionId = $this->subscriptionOf($invoice);
        $nextAttempt = $invoice['next_payment_attempt'] ?? null;

        if ($subscriptionId === null) {
            return new NothingToRecord('Not a subscription invoice.');
        }

        return new InstallmentFailed(
            paymentId: (string) ($invoice['id'] ?? ''),
            subscriptionId: $subscriptionId,
            attemptCount: max(1, (int) ($invoice['attempt_count'] ?? 1)),
            failedAt: $event->occurredAt,
            nextAttemptAt: is_int($nextAttempt) ? $this->at($nextAttempt) : null,
            reason: $this->declineOf($invoice),
        );
    }

    private function fromSubscription(WebhookEvent $event): GatewayNotification
    {
        $subscription = $event->object;
        $item = (array) data_get($subscription, 'items.data.0', []);
        $unitAmount = data_get($item, 'price.unit_amount');
        $interval = $this->text(data_get($item, 'price.recurring.interval'));
        $periodEnd = $item['current_period_end'] ?? $subscription['current_period_end'] ?? null;
        $ended = $subscription['canceled_at'] ?? $subscription['ended_at'] ?? null;

        $status = $event->type === 'customer.subscription.deleted'
            ? RecurringPlanStatus::Canceled
            : $this->planStatus($subscription);
        $subscriptionId = (string) ($subscription['id'] ?? '');

        return new SubscriptionChanged(
            subscriptionId: $subscriptionId,
            status: $status,
            amountCents: is_int($unitAmount) ? $unitAmount * max(1, (int) ($item['quantity'] ?? 1)) : null,
            frequency: $interval === null
                ? null
                : $this->frequencyOfInterval($interval, (int) data_get($item, 'price.recurring.interval_count', 1)),
            nextChargeOn: $status !== RecurringPlanStatus::Canceled && is_int($periodEnd) ? $this->at($periodEnd) : null,
            canceledAt: $status === RecurringPlanStatus::Canceled
                ? (is_int($ended) ? $this->at($ended) : $event->occurredAt)
                : null,
            paymentMethodExpiresOn: $status === RecurringPlanStatus::Canceled || $subscriptionId === ''
                ? null
                : $this->cardExpiryOf($subscriptionId),
        );
    }

    /**
     * The month the card a subscription charges expires in, as that month's
     * last day. The card is the subscription's default payment method, or
     * its customer's when the subscription names none.
     *
     * No event carries it, so the subscription is read from Stripe. Null
     * when Stripe cannot show the subscription or it charges no card: the
     * month is worth having, and nothing is held up for it.
     */
    private function cardExpiryOf(string $subscriptionId): ?CarbonImmutable
    {
        try {
            $subscription = $this->ask(fn (StripeClient $stripe): array => $stripe->subscriptions
                ->retrieve($subscriptionId, ['expand' => ['default_payment_method', 'customer.invoice_settings.default_payment_method']])
                ->toArray());
        } catch (GatewayUnavailableException) {
            return null;
        }

        $method = data_get($subscription, 'default_payment_method')
            ?? data_get($subscription, 'customer.invoice_settings.default_payment_method');
        $month = data_get($method, 'card.exp_month');
        $year = data_get($method, 'card.exp_year');

        return is_int($month) && is_int($year) && $month >= 1 && $month <= 12 && $year >= 2000 && $year <= 2999
            ? CarbonImmutable::parse(sprintf('%04d-%02d-01', $year, $month))->endOfMonth()->startOfDay()
            : null;
    }

    /**
     * Why an invoice's payment failed, in this driver's own words for
     * Stripe's code. Stripe's message is never used: it can describe the
     * card.
     *
     * A failed invoice does not say why, so its payment is read from Stripe.
     * Null when Stripe cannot show one that failed.
     *
     * @param  array<string, mixed>  $invoice
     */
    private function declineOf(array $invoice): ?string
    {
        $invoiceId = $this->id($invoice['id'] ?? null);
        $paymentIntent = $invoice['payment_intent'] ?? data_get($invoice, 'payments.data.0.payment.payment_intent');

        try {
            if (is_string($paymentIntent) && $paymentIntent !== '') {
                $paymentIntent = $this->ask(fn (StripeClient $stripe): array => $stripe->paymentIntents->retrieve($paymentIntent)->toArray());
            } elseif (! is_array($paymentIntent) && $invoiceId !== null) {
                $payments = data_get($this->ask(fn (StripeClient $stripe): array => $stripe->invoicePayments
                    ->all(['invoice' => $invoiceId, 'limit' => 5, 'expand' => ['data.payment.payment_intent']])
                    ->toArray()), 'data');
                $paymentIntent = collect(is_array($payments) ? $payments : [])
                    ->map(fn (mixed $payment): mixed => data_get($payment, 'payment.payment_intent'))
                    ->first(fn (mixed $intent): bool => is_array(data_get($intent, 'last_payment_error')));
            }
        } catch (GatewayUnavailableException) {
            return null;
        }

        $code = $this->text(data_get($paymentIntent, 'last_payment_error.decline_code'))
            ?? $this->text(data_get($paymentIntent, 'last_payment_error.code'));

        return $code === null ? null : (self::DECLINE_REASONS[$code] ?? 'The payment was declined');
    }

    /**
     * A refund. The charge carries the total refunded so far, so a second
     * partial refund reports the sum of both.
     */
    private function fromRefundedCharge(WebhookEvent $event): GatewayNotification
    {
        $charge = $event->object;
        $chargeId = (string) ($charge['id'] ?? '');
        $refundedCents = (int) ($charge['amount_refunded'] ?? 0);

        if ($refundedCents <= 0) {
            return new NothingToRecord('Nothing was refunded.');
        }

        return new PaymentReturned(
            paymentIds: $this->paymentIdsOf($charge['payment_intent'] ?? null, $charge['invoice'] ?? null, $chargeId),
            amountCents: $refundedCents,
            isRunningTotal: true,
            currency: $this->currency($charge),
            returnedAt: $event->occurredAt,
            reason: ReversalReason::Refund,
            reference: "{$chargeId}:refunded:{$refundedCents}",
        );
    }

    /**
     * A dispute that Stripe settled by withdrawing the funds.
     */
    private function fromDispute(WebhookEvent $event): GatewayNotification
    {
        $dispute = $event->object;

        return new PaymentReturned(
            paymentIds: $this->paymentIdsOf($dispute['payment_intent'] ?? null, null, $this->id($dispute['charge'] ?? null)),
            amountCents: (int) ($dispute['amount'] ?? 0),
            isRunningTotal: false,
            currency: $this->currency($dispute),
            returnedAt: $event->occurredAt,
            reason: ReversalReason::Chargeback,
            reference: (string) ($dispute['id'] ?? ''),
        );
    }

    /**
     * Every identifier a gift for a payment may be recorded under: its
     * payment intent, the invoice the intent paid, and its charge.
     *
     * @return list<string>
     */
    private function paymentIdsOf(mixed $paymentIntent, mixed $invoice, ?string $chargeId): array
    {
        $paymentId = $this->id($paymentIntent);
        $invoiceId = $this->id($invoice);

        if ($paymentId !== null && $invoiceId === null) {
            $invoiceId = $this->id($this->invoicePaidBy($paymentId, withInvoice: false));
        }

        return array_values(array_filter([$paymentId, $invoiceId, $chargeId], filled(...)));
    }

    /**
     * The invoice a payment intent paid, if it paid one: the invoice itself
     * when asked for, and its identifier otherwise.
     *
     * @return array<string, mixed>|string|null
     */
    private function invoicePaidBy(string $paymentId, bool $withInvoice): array|string|null
    {
        $payment = $this->first(fn (StripeClient $stripe): array => $stripe->invoicePayments
            ->all([
                'payment' => ['type' => 'payment_intent', 'payment_intent' => $paymentId],
                'limit' => 1,
                ...($withInvoice ? ['expand' => ['data.invoice']] : []),
            ])
            ->toArray());

        $invoice = $payment['invoice'] ?? null;

        return is_array($invoice) || is_string($invoice) ? $invoice : null;
    }

    /**
     * The charge that settled a payment intent, read from Stripe when the
     * event carries only its identifier.
     *
     * @param  array<string, mixed>  $intent
     * @return array<string, mixed>
     */
    private function chargeOf(array $intent): array
    {
        $charge = $intent['latest_charge'] ?? null;

        if (is_array($charge)) {
            return $charge;
        }

        return is_string($charge) && $charge !== ''
            ? $this->ask(fn (StripeClient $stripe): array => $stripe->charges->retrieve($charge)->toArray())
            : [];
    }

    /**
     * How an invoice was paid, or null when Stripe has no charge to show
     * for it. An invoice that does not name its payment has it looked up.
     *
     * @param  array<string, mixed>  $invoice
     */
    private function methodOfInvoice(array $invoice): ?PaymentMethod
    {
        $allowed = $this->types(data_get($invoice, 'payment_settings.payment_method_types'));
        $payment = data_get($invoice, 'payments.data.0.payment');
        $paymentIntent = $invoice['payment_intent'] ?? data_get($payment, 'payment_intent');
        $charge = $invoice['charge'] ?? data_get($payment, 'charge');
        $invoiceId = $this->id($invoice['id'] ?? null);

        if ($paymentIntent === null && $charge === null && $invoiceId !== null && $this->oneKind($allowed) === null) {
            $payment = data_get($this->first(fn (StripeClient $stripe): array => $stripe->invoicePayments
                ->all(['invoice' => $invoiceId, 'status' => 'paid', 'limit' => 1])
                ->toArray()), 'payment');
            $paymentIntent = data_get($payment, 'payment_intent');
            $charge = data_get($payment, 'charge');
        }

        return $this->methodUsed($paymentIntent, $charge, $allowed);
    }

    /**
     * How a payment was made: by the charge the event carries, else by the
     * methods it was allowed when they are all of one kind, else by the
     * charge as Stripe has it. Null when there is no charge to read.
     *
     * @param  mixed  $paymentIntent  A payment intent or its identifier.
     * @param  mixed  $charge  A charge or its identifier.
     * @param  list<string>  $allowed  The methods the payment was allowed to use.
     */
    private function methodUsed(mixed $paymentIntent, mixed $charge, array $allowed): ?PaymentMethod
    {
        $charge ??= data_get($paymentIntent, 'latest_charge');
        $type = $this->text(data_get($charge, 'payment_method_details.type'));

        if ($type !== null) {
            return $this->paymentMethod($type);
        }

        $onlyKind = $this->oneKind($allowed);

        if ($onlyKind !== null) {
            return $onlyKind;
        }

        $chargeId = $this->id($charge);
        $paymentId = $this->id($paymentIntent);

        $charge = match (true) {
            $chargeId !== null => $this->ask(fn (StripeClient $stripe): array => $stripe->charges->retrieve($chargeId)->toArray()),
            $paymentId !== null => data_get($this->ask(fn (StripeClient $stripe): array => $stripe->paymentIntents
                ->retrieve($paymentId, ['expand' => ['latest_charge']])
                ->toArray()), 'latest_charge'),
            default => null,
        };

        $type = $this->text(data_get($charge, 'payment_method_details.type'));

        return $type === null ? null : $this->paymentMethod($type);
    }

    /**
     * The one way a payment could have been made, when every method it was
     * allowed is recorded the same way. Null when the list leaves it open.
     *
     * @param  list<string>  $allowed
     */
    private function oneKind(array $allowed): ?PaymentMethod
    {
        $kinds = array_values(array_unique(array_map(fn (string $type): string => $this->paymentMethod($type)->value, $allowed)));

        return count($kinds) === 1 ? PaymentMethod::from($kinds[0]) : null;
    }

    /**
     * A list of payment method types as Stripe gives it, which may be null.
     *
     * @return list<string>
     */
    private function types(mixed $types): array
    {
        return array_values(array_filter((array) $types, is_string(...)));
    }

    /**
     * The subscription an invoice belongs to, in the current shape of an
     * invoice or the earlier one.
     *
     * @param  array<string, mixed>  $invoice
     */
    private function subscriptionOf(array $invoice): ?string
    {
        return $this->id(data_get($invoice, 'parent.subscription_details.subscription') ?? ($invoice['subscription'] ?? null));
    }

    /**
     * @param  array<string, mixed>  $subscription
     */
    private function planStatus(array $subscription): ?RecurringPlanStatus
    {
        $status = $subscription['status'] ?? null;

        if (in_array($status, ['active', 'trialing'], true) && ($subscription['pause_collection'] ?? null) !== null) {
            return RecurringPlanStatus::Paused;
        }

        return match ($status) {
            'active', 'trialing' => RecurringPlanStatus::Active,
            'past_due' => RecurringPlanStatus::PastDue,
            'unpaid' => RecurringPlanStatus::Failed,
            'paused' => RecurringPlanStatus::Paused,
            'canceled', 'incomplete_expired' => RecurringPlanStatus::Canceled,
            default => null,
        };
    }

    /**
     * How often an invoice line recurs: from its price when the line
     * carries one, and from the length of its period otherwise.
     *
     * @param  array<string, mixed>  $line
     */
    private function frequencyOfLine(array $line): RecurringFrequency
    {
        $interval = $this->text(data_get($line, 'price.recurring.interval') ?? data_get($line, 'plan.interval'));

        if ($interval !== null) {
            return $this->frequencyOfInterval(
                $interval,
                (int) (data_get($line, 'price.recurring.interval_count') ?? data_get($line, 'plan.interval_count') ?? 1),
            );
        }

        $start = data_get($line, 'period.start');
        $end = data_get($line, 'period.end');

        return is_int($start) && is_int($end)
            ? $this->frequencyOfDays(intdiv($end - $start, 86_400))
            : RecurringFrequency::Monthly;
    }

    /**
     * How Stripe is told to repeat a price.
     *
     * @return array{interval: string, interval_count: int}
     */
    private function recurring(RecurringFrequency $frequency): array
    {
        return match ($frequency) {
            RecurringFrequency::Weekly => ['interval' => 'week', 'interval_count' => 1],
            RecurringFrequency::Monthly => ['interval' => 'month', 'interval_count' => 1],
            RecurringFrequency::Quarterly => ['interval' => 'month', 'interval_count' => 3],
            RecurringFrequency::Annual => ['interval' => 'year', 'interval_count' => 1],
        };
    }

    private function frequencyOfInterval(string $interval, int $count): RecurringFrequency
    {
        $days = match ($interval) {
            'day' => 1,
            'week' => 7,
            'year' => 365,
            default => 30,
        };

        return $this->frequencyOfDays($days * max(1, $count));
    }

    private function frequencyOfDays(int $days): RecurringFrequency
    {
        return match (true) {
            $days <= 10 => RecurringFrequency::Weekly,
            $days <= 45 => RecurringFrequency::Monthly,
            $days <= 135 => RecurringFrequency::Quarterly,
            default => RecurringFrequency::Annual,
        };
    }

    private function paymentMethod(?string $type): PaymentMethod
    {
        return match (true) {
            $type === null, $type === 'card', $type === 'card_present', $type === 'link' => PaymentMethod::Card,
            in_array($type, self::BANK_DEBITS, true) => PaymentMethod::Ach,
            default => PaymentMethod::Other,
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function event(array $data, string $payloadHash): WebhookEvent
    {
        $object = data_get($data, 'data.object');

        if (! is_string($data['id'] ?? null) || ! is_string($data['type'] ?? null) || ! is_array($object)) {
            throw new InvalidWebhookException('The webhook body is not an event.');
        }

        return new WebhookEvent(
            provider: self::PROVIDER,
            id: $data['id'],
            type: $data['type'],
            livemode: (bool) ($data['livemode'] ?? false),
            occurredAt: $this->at((int) ($data['created'] ?? time())),
            object: $object,
            payloadHash: $payloadHash,
        );
    }

    /**
     * The first item of a list Stripe returns, if it has one.
     *
     * @param  Closure(StripeClient): array<string, mixed>  $request
     * @return array<string, mixed>|null
     */
    private function first(Closure $request): ?array
    {
        $item = data_get($this->ask($request), 'data.0');

        return is_array($item) ? $item : null;
    }

    /**
     * Ask Stripe for something, and say plainly when it cannot be asked.
     *
     * @template TResult
     *
     * @param  Closure(StripeClient): TResult  $request
     * @return TResult
     *
     * @throws GatewayUnavailableException
     */
    private function ask(Closure $request): mixed
    {
        if (! $this->mode()->isConfigured()) {
            throw new GatewayUnavailableException('Stripe is not configured yet. Set STRIPE_SECRET in the environment.');
        }

        try {
            return $request($this->client());
        } catch (AuthenticationException $exception) {
            throw new GatewayUnavailableException('Stripe did not accept the secret key. Check STRIPE_SECRET.', previous: $exception);
        } catch (ApiConnectionException $exception) {
            throw new GatewayUnavailableException('Stripe could not be reached. Try again shortly.', previous: $exception);
        } catch (ApiErrorException $exception) {
            throw new GatewayUnavailableException("Stripe returned an error: {$exception->getMessage()}", previous: $exception);
        }
    }

    private function client(): StripeClient
    {
        // A request that hangs would hold a webhook open. Stripe retries one
        // that fails, so it is better to give up early.
        CurlClient::instance()->setTimeout(20)->setConnectTimeout(10);

        return new StripeClient(['api_key' => trim((string) $this->secret)]);
    }

    /**
     * An identifier Stripe gives as a string, or as the object it names.
     */
    private function id(mixed $value): ?string
    {
        $id = is_array($value) ? ($value['id'] ?? null) : $value;

        return is_string($id) && $id !== '' ? $id : null;
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function currency(array $object): string
    {
        return strtoupper((string) ($object['currency'] ?? 'usd'));
    }

    /**
     * A record's identifier named in an object's metadata, such as the fund.
     *
     * @param  array<string, mixed>  $object
     */
    private function metadataId(array $object, string $key): ?int
    {
        $value = data_get($object, "metadata.{$key}");

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /**
     * @return list<string>
     */
    private function references(mixed ...$identifiers): array
    {
        return array_values(array_unique(array_filter(array_map($this->id(...), $identifiers))));
    }

    private function at(int $timestamp): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestamp($timestamp, (string) config('app.timezone'));
    }
}
