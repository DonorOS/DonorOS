<?php

declare(strict_types=1);

use App\Enums\PaymentMethod;
use App\Enums\RecurringPlanStatus;
use App\Models\Gift;
use App\Models\RecurringPlan;
use Tests\Fixtures\StripeEvents;

/*
 * Two things a Stripe event does not carry, which the driver reads from
 * Stripe: the month the card a subscription charges expires, and why a
 * charge failed. Neither is allowed to hold up an event.
 */

/**
 * How the driver asks Stripe for a subscription and the card it charges.
 */
const SUBSCRIPTION_WITH_ITS_CARD = [
    'method' => 'GET',
    'path' => '/v1/subscriptions/sub_1',
    'params' => ['expand' => ['default_payment_method', 'customer.invoice_settings.default_payment_method']],
];

/**
 * A customer whose default payment method for invoices is the given one.
 *
 * @param  array<string, mixed>|null  $paymentMethod
 * @return array<string, mixed>
 */
function stripeCustomerPayingWith(?array $paymentMethod): array
{
    return ['id' => 'cus_1', 'object' => 'customer', 'invoice_settings' => ['default_payment_method' => $paymentMethod]];
}

/**
 * Ada Lovelace's plan for subscription sub_1, paid by a card that expires
 * in March 2027.
 */
function adasCardPlan(): RecurringPlan
{
    return RecurringPlan::factory()->create([
        'processor_subscription_id' => 'sub_1',
        'payment_method' => PaymentMethod::Card,
        'payment_method_expires_on' => '2027-03-31',
    ]);
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
});

it('keeps the month the subscription\'s card expires when a charge is paid', function () {
    $stripe = connectStripeWithSubscription(['default_payment_method' => StripeEvents::cardPaymentMethod()]);
    defaultFund();

    stripeSends('invoice.paid', StripeEvents::invoice())->assertOk()->assertJson(['status' => 'processed']);

    expect(RecurringPlan::query()->sole()->payment_method_expires_on->toDateString())->toBe('2027-03-31')
        ->and($stripe->requests)->toBe([SUBSCRIPTION_WITH_ITS_CARD]);
});

it('reads the customer\'s card when the subscription names none of its own', function () {
    connectStripeWithSubscription([
        'default_payment_method' => null,
        'customer' => stripeCustomerPayingWith(StripeEvents::cardPaymentMethod(['exp_month' => 12, 'exp_year' => 2028])),
    ]);
    defaultFund();

    stripeSends('invoice.paid', StripeEvents::invoice())->assertJson(['status' => 'processed']);

    expect(RecurringPlan::query()->sole()->payment_method_expires_on->toDateString())->toBe('2028-12-31');
});

it('records the charge with no expiry when Stripe shows no card for the subscription', function (Closure $arrange) {
    $arrange();
    defaultFund();

    stripeSends('invoice.paid', StripeEvents::invoice())->assertOk()->assertJson(['status' => 'processed']);

    expect(RecurringPlan::query()->sole()->payment_method_expires_on)->toBeNull()
        ->and(Gift::query()->sole()->amount_cents)->toBe(2_500);
})->with([
    'no payment method anywhere' => [fn () => connectStripeWithSubscription(['default_payment_method' => null, 'customer' => stripeCustomerPayingWith(null)])],
    'a subscription paid from a bank account, though the customer has a card' => [fn () => connectStripeWithSubscription([
        'default_payment_method' => ['id' => 'pm_2', 'object' => 'payment_method', 'type' => 'us_bank_account', 'us_bank_account' => ['bank_name' => 'Riverbend Credit Union']],
        'customer' => stripeCustomerPayingWith(StripeEvents::cardPaymentMethod()),
    ])],
    'a card with no month Stripe can give' => [fn () => connectStripeWithSubscription([
        'default_payment_method' => StripeEvents::cardPaymentMethod(['exp_month' => null, 'exp_year' => null]),
    ])],
    'a subscription Stripe does not have' => [fn () => connectStripe()->respond(
        'GET /v1/subscriptions/sub_1',
        ['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'No such subscription: sub_1']],
        404,
    )],
]);

it('keeps the expiry the plan has when Stripe cannot show the subscription at a later charge', function () {
    connectStripe()->respond(
        'GET /v1/subscriptions/sub_1',
        ['error' => ['type' => 'api_error', 'message' => 'An error occurred with our connection to Stripe.']],
        500,
    );
    defaultFund();
    $plan = adasCardPlan();

    stripeSends('invoice.paid', StripeEvents::invoice())->assertOk()->assertJson(['status' => 'processed']);

    expect($plan->refresh()->payment_method_expires_on->toDateString())->toBe('2027-03-31')
        ->and($plan->gifts()->count())->toBe(1);
});

it('follows the subscription to a newer card when it changes', function (string $type) {
    $stripe = connectStripeWithSubscription([
        'default_payment_method' => StripeEvents::cardPaymentMethod(['exp_month' => 11, 'exp_year' => 2029]),
    ]);
    $plan = adasCardPlan();

    stripeSends($type, StripeEvents::subscription())->assertOk()->assertJson(['status' => 'processed']);

    expect($plan->refresh()->payment_method_expires_on->toDateString())->toBe('2029-11-30')
        ->and($stripe->requests)->toBe([SUBSCRIPTION_WITH_ITS_CARD]);
})->with([
    'customer.subscription.updated',
    'customer.subscription.resumed',
]);

it('asks Stripe nothing about the card of a subscription that has ended', function () {
    $stripe = connectStripe();
    $plan = adasCardPlan();

    stripeSends('customer.subscription.deleted', StripeEvents::subscription(['status' => 'canceled', 'canceled_at' => StripeEvents::OCCURRED_AT]))
        ->assertJson(['status' => 'processed']);

    expect($plan->refresh()->status)->toBe(RecurringPlanStatus::Canceled)
        ->and($stripe->sent())->toBe([]);
});

it('keeps why Stripe says a charge failed, in the driver\'s own words', function (array $error, string $reason) {
    $stripe = connectStripe()->respondWithList('GET /v1/invoice_payments', StripeEvents::failedInvoicePayment($error));
    $plan = adasCardPlan();

    stripeSends('invoice.payment_failed', StripeEvents::invoice([
        'status' => 'open',
        'amount_paid' => 0,
        'attempt_count' => 1,
        'next_payment_attempt' => StripeEvents::OCCURRED_AT + 3 * 86_400,
    ]))->assertOk()->assertJson(['status' => 'processed']);

    expect($plan->refresh()->last_failure_reason)->toBe("{$reason}. Next attempt on Dec 13, 2026")
        ->and($plan->status)->toBe(RecurringPlanStatus::PastDue)
        ->and($stripe->requests)->toBe([[
            'method' => 'GET',
            'path' => '/v1/invoice_payments',
            'params' => ['invoice' => 'in_1', 'limit' => 5, 'expand' => ['data.payment.payment_intent']],
        ]]);
})->with([
    'the bank\'s reason, where it gives one' => [['code' => 'card_declined', 'decline_code' => 'insufficient_funds'], 'Insufficient funds'],
    'a card that has expired' => [['code' => 'expired_card', 'decline_code' => null], 'The card has expired'],
    'a card reported stolen, of which no more is said' => [['code' => 'card_declined', 'decline_code' => 'stolen_card'], 'The card was declined'],
    'a payment the donor must confirm' => [['code' => 'authentication_required', 'decline_code' => null], 'The bank asked the donor to confirm the payment'],
    'a code the driver does not know' => [['code' => 'card_declined', 'decline_code' => 'a_code_of_the_future'], 'The payment was declined'],
]);

it('never keeps Stripe\'s own message about a failed charge', function () {
    connectStripe()->respondWithList('GET /v1/invoice_payments', StripeEvents::failedInvoicePayment([
        'message' => 'Your card ending in 4242 was declined.',
    ]));
    $plan = adasCardPlan();

    stripeSends('invoice.payment_failed', StripeEvents::invoice(['status' => 'open', 'amount_paid' => 0, 'next_payment_attempt' => null]))
        ->assertJson(['status' => 'processed']);

    expect($plan->refresh()->last_failure_reason)->toBe('Insufficient funds. No further attempts are scheduled')
        ->and(json_encode($plan->getAttributes()))->not->toContain('4242');
});

it('reads the payment an invoice names, in the shape earlier API versions send', function () {
    $stripe = connectStripe()->respond('GET /v1/payment_intents/pi_1', StripeEvents::paymentIntent([
        'status' => 'requires_payment_method',
        'last_payment_error' => ['code' => 'expired_card'],
    ]));
    $plan = adasCardPlan();

    stripeSends('invoice.payment_failed', StripeEvents::invoice([
        'status' => 'open',
        'amount_paid' => 0,
        'next_payment_attempt' => null,
        'payment_intent' => 'pi_1',
    ]))->assertJson(['status' => 'processed']);

    expect($plan->refresh()->last_failure_reason)->toBe('The card has expired. No further attempts are scheduled')
        ->and($stripe->sent())->toBe(['GET /v1/payment_intents/pi_1']);
});

it('marks the plan all the same when Stripe cannot say why a charge failed', function (Closure $arrange) {
    $arrange();
    $plan = adasCardPlan();

    stripeSends('invoice.payment_failed', StripeEvents::invoice(['status' => 'open', 'amount_paid' => 0, 'attempt_count' => 4, 'next_payment_attempt' => null]))
        ->assertOk()
        ->assertJson(['status' => 'processed']);

    expect($plan->refresh()->only(['status', 'failure_count', 'last_failure_reason']))->toBe([
        'status' => RecurringPlanStatus::Failed,
        'failure_count' => 4,
        'last_failure_reason' => 'No further attempts are scheduled',
    ]);
})->with([
    'no payment is listed for the invoice' => [fn () => connectStripe()->respondWithList('GET /v1/invoice_payments')],
    'the payment listed has no error' => [fn () => connectStripe()->respondWithList('GET /v1/invoice_payments', [
        'id' => 'inpay_1',
        'object' => 'invoice_payment',
        'payment' => ['type' => 'payment_intent', 'payment_intent' => StripeEvents::paymentIntent(['last_payment_error' => null])],
    ])],
    'Stripe answers with an error' => [fn () => connectStripe()->respond(
        'GET /v1/invoice_payments',
        ['error' => ['type' => 'api_error', 'message' => 'An error occurred with our connection to Stripe.']],
        500,
    )],
]);
