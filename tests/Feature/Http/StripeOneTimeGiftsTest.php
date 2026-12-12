<?php

declare(strict_types=1);

use App\Enums\GiftStatus;
use App\Enums\PaymentMethod;
use App\Enums\WebhookEventStatus;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\PaymentWebhookEvent;
use Tests\Fixtures\FakeStripe;
use Tests\Fixtures\StripeEvents;

/**
 * Prepare Stripe's answers for a payment made outside Checkout and outside
 * a subscription, settled by the given charge.
 *
 * @param  array<string, mixed>  $charge
 */
function standalonePayment(FakeStripe $stripe, array $charge = []): FakeStripe
{
    return $stripe
        ->respondWithList('GET /v1/checkout/sessions')
        ->respondWithList('GET /v1/invoice_payments')
        ->respond('GET /v1/charges/ch_1', StripeEvents::charge($charge));
}

/**
 * Prepare Stripe's answer for the payment intent of a Checkout session,
 * settled by a charge made the given way, or by no charge at all.
 */
function checkoutPaidBy(FakeStripe $stripe, ?string $type): FakeStripe
{
    return $stripe->respond('GET /v1/payment_intents/pi_1', StripeEvents::paymentIntent([
        'latest_charge' => $type === null ? null : StripeEvents::charge(['payment_method_details' => ['type' => $type]]),
    ]));
}

it('records and posts a card gift when a Checkout payment completes', function () {
    $stripe = connectStripe();
    $fund = defaultFund('General Fund');

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession())
        ->assertOk()
        ->assertExactJson(['received' => true, 'status' => 'processed', 'duplicate' => false]);

    $gift = Gift::query()->sole();
    $donor = Constituent::query()->sole();

    expect($gift->status)->toBe(GiftStatus::Posted)
        ->and($gift->amount_cents)->toBe(5_000)
        ->and($gift->currency)->toBe('USD')
        ->and($gift->payment_method)->toBe(PaymentMethod::Card)
        ->and($gift->gift_date->toDateString())->toBe('2026-12-10')
        ->and($gift->processor)->toBe('stripe')
        ->and($gift->processor_payment_id)->toBe('pi_1')
        ->and($gift->donor_id)->toBe($donor->id)
        ->and($gift->designations()->sole()->only(['fund_id', 'campaign_id', 'amount_cents']))
        ->toBe(['fund_id' => $fund->id, 'campaign_id' => null, 'amount_cents' => 5_000])
        ->and($gift->externalReferences()->pluck('external_id', 'source')->all())->toBe(['stripe' => 'cs_test_1'])
        ->and($donor->display_name)->toBe('Ada Lovelace')
        ->and($donor->household_id)->not->toBeNull()
        ->and($donor->primaryEmail?->email)->toBe('ada@example.org')
        ->and($donor->externalReferences()->pluck('external_id', 'source')->all())->toBe(['stripe' => 'cus_1'])
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe('Recorded a $50.00 gift from Ada Lovelace to General Fund.')
        ->and($stripe->sent())->toBe([]);
});

it('gives the gift to the constituent who already has the email address', function () {
    connectStripe();
    defaultFund();
    $ada = Constituent::factory()->create();
    EmailAddress::factory()->primary()->create(['constituent_id' => $ada->id, 'email' => 'ada@example.org']);

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession())->assertJson(['status' => 'processed']);

    expect(Constituent::query()->count())->toBe(1)
        ->and(Gift::query()->sole()->donor_id)->toBe($ada->id)
        ->and($ada->emailAddresses()->count())->toBe(1);
});

it('designates the gift to the fund and campaign the payment names', function () {
    connectStripe();
    defaultFund('General Fund');
    $fund = Fund::factory()->create(['name' => 'Scholarship Fund']);
    $campaign = Campaign::factory()->create();

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession([
        'metadata' => ['fund_id' => (string) $fund->id, 'campaign_id' => (string) $campaign->id],
    ]))->assertJson(['status' => 'processed']);

    expect(Gift::query()->sole()->designations()->sole()->only(['fund_id', 'campaign_id']))
        ->toBe(['fund_id' => $fund->id, 'campaign_id' => $campaign->id])
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe('Recorded a $50.00 gift from Ada Lovelace to Scholarship Fund.');
});

it('uses the default fund, and says so, when the payment names a fund that is archived', function () {
    connectStripe();
    $default = defaultFund('General Fund');
    $archived = Fund::factory()->archived()->create();

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession(['metadata' => ['fund_id' => (string) $archived->id]]))
        ->assertJson(['status' => 'processed']);

    expect(Gift::query()->sole()->designations()->sole()->fund_id)->toBe($default->id)
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe(
            "Recorded a \$50.00 gift from Ada Lovelace to General Fund. The payment named fund {$archived->id}, which is archived or unknown, so the default fund was used.",
        );
});

it('waits for a bank debit to clear, then records it as ACH', function () {
    $stripe = checkoutPaidBy(connectStripe(), 'us_bank_account');
    defaultFund();
    $session = ['payment_method_types' => ['card', 'us_bank_account']];

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession([...$session, 'payment_status' => 'unpaid']), 'evt_1')
        ->assertExactJson(['received' => true, 'status' => 'skipped', 'duplicate' => false]);

    expect(Gift::query()->count())->toBe(0)
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe('Waiting for the payment to clear.')
        ->and($stripe->sent())->toBe([]);

    stripeSends('checkout.session.async_payment_succeeded', StripeEvents::checkoutSession($session), 'evt_2')
        ->assertJson(['status' => 'processed']);

    expect(Gift::query()->sole()->payment_method)->toBe(PaymentMethod::Ach);
});

it('records a Checkout payment by the method the donor used, whatever else the session allowed', function (string $event, string $used, PaymentMethod $expected) {
    $stripe = checkoutPaidBy(connectStripe(), $used);
    defaultFund();

    stripeSends($event, StripeEvents::checkoutSession(['payment_method_types' => ['card', 'us_bank_account', 'cashapp']]))
        ->assertJson(['status' => 'processed']);

    expect(Gift::query()->sole()->payment_method)->toBe($expected)
        ->and($stripe->requests)->toBe([
            ['method' => 'GET', 'path' => '/v1/payment_intents/pi_1', 'params' => ['expand' => ['latest_charge']]],
        ]);
})->with([
    'a card' => ['checkout.session.completed', 'card', PaymentMethod::Card],
    'a US bank account' => ['checkout.session.async_payment_succeeded', 'us_bank_account', PaymentMethod::Ach],
    'a wallet DonorOS has no name for' => ['checkout.session.completed', 'cashapp', PaymentMethod::Other],
]);

it('asks Stripe nothing about a Checkout payment that could only be made one way', function (array $allowed, PaymentMethod $expected) {
    $stripe = connectStripe();
    defaultFund();

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession(['payment_method_types' => $allowed]))
        ->assertJson(['status' => 'processed']);

    expect(Gift::query()->sole()->payment_method)->toBe($expected)
        ->and($stripe->sent())->toBe([]);
})->with([
    'by card, or a card saved with Link' => [['card', 'link'], PaymentMethod::Card],
    'by bank debit' => [['us_bank_account'], PaymentMethod::Ach],
]);

it('reads the charge from the session when the session carries it', function () {
    $stripe = connectStripe();
    defaultFund();

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession([
        'payment_method_types' => ['card', 'us_bank_account'],
        'payment_intent' => StripeEvents::paymentIntent([
            'latest_charge' => StripeEvents::charge(['payment_method_details' => ['type' => 'us_bank_account']]),
        ]),
    ]))->assertJson(['status' => 'processed']);

    $gift = Gift::query()->sole();

    expect($gift->payment_method)->toBe(PaymentMethod::Ach)
        ->and($gift->processor_payment_id)->toBe('pi_1')
        ->and($stripe->sent())->toBe([]);
});

it('goes by how a Checkout payment cleared when Stripe has no charge to show for it', function (string $event, PaymentMethod $expected) {
    checkoutPaidBy(connectStripe(), null);
    defaultFund();

    stripeSends($event, StripeEvents::checkoutSession(['payment_method_types' => ['card', 'us_bank_account']]))
        ->assertJson(['status' => 'processed']);

    expect(Gift::query()->sole()->payment_method)->toBe($expected);
})->with([
    'at once, as a card does' => ['checkout.session.completed', PaymentMethod::Card],
    'days later, as a bank debit does' => ['checkout.session.async_payment_succeeded', PaymentMethod::Ach],
]);

it('asks for a Checkout payment again, rather than guess, when Stripe cannot be reached for its charge', function () {
    $stripe = connectStripe()->goOffline();
    defaultFund();
    $session = StripeEvents::checkoutSession(['payment_method_types' => ['card', 'us_bank_account']]);

    stripeSends('checkout.session.completed', $session)->assertStatus(500);

    expect(Gift::query()->count())->toBe(0)
        ->and(PaymentWebhookEvent::query()->sole()->error)->toBe('Stripe could not be reached. Try again shortly.');

    checkoutPaidBy($stripe->goOffline(false), 'card');

    stripeSends('checkout.session.completed', $session)->assertOk()->assertJson(['status' => 'processed']);

    expect(Gift::query()->sole()->payment_method)->toBe(PaymentMethod::Card);
});

it('records nothing for a Checkout session that took no payment of its own', function (array $session, string $reason) {
    connectStripe();
    defaultFund();

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession($session))
        ->assertExactJson(['received' => true, 'status' => 'skipped', 'duplicate' => false]);

    expect(Gift::query()->count())->toBe(0)
        ->and(Constituent::query()->count())->toBe(0)
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe($reason);
})->with([
    'a new subscription' => [
        ['mode' => 'subscription', 'payment_intent' => null, 'subscription' => 'sub_1'],
        'A new subscription. Its gifts are recorded from its invoices.',
    ],
    'a saved payment method' => [['mode' => 'setup', 'payment_intent' => null], 'No payment was taken.'],
    'nothing owed' => [['payment_intent' => null, 'amount_total' => 0, 'payment_status' => 'no_payment_required'], 'No payment was taken.'],
]);

it('records a payment made outside Checkout from its payment intent', function () {
    $stripe = standalonePayment(connectStripe());
    defaultFund('General Fund');

    stripeSends('payment_intent.succeeded', StripeEvents::paymentIntent())
        ->assertOk()
        ->assertExactJson(['received' => true, 'status' => 'processed', 'duplicate' => false]);

    $gift = Gift::query()->sole();

    expect($gift->status)->toBe(GiftStatus::Posted)
        ->and($gift->amount_cents)->toBe(5_000)
        ->and($gift->payment_method)->toBe(PaymentMethod::Card)
        ->and($gift->gift_date->toDateString())->toBe('2026-12-10')
        ->and($gift->processor_payment_id)->toBe('pi_1')
        ->and($gift->externalReferences()->pluck('external_id')->all())->toBe(['ch_1'])
        ->and($gift->donor->display_name)->toBe('Ada Lovelace')
        ->and($gift->donor->primaryEmail?->email)->toBe('ada@example.org')
        ->and($stripe->sent())->toBe(['GET /v1/checkout/sessions', 'GET /v1/invoice_payments', 'GET /v1/charges/ch_1']);
});

it('records the payment method the charge was made with', function (string $type, PaymentMethod $expected) {
    standalonePayment(connectStripe(), ['payment_method_details' => ['type' => $type]]);
    defaultFund();

    stripeSends('payment_intent.succeeded', StripeEvents::paymentIntent())->assertJson(['status' => 'processed']);

    expect(Gift::query()->sole()->payment_method)->toBe($expected);
})->with([
    'a card' => ['card', PaymentMethod::Card],
    'a saved card through Link' => ['link', PaymentMethod::Card],
    'a US bank account' => ['us_bank_account', PaymentMethod::Ach],
    'a SEPA debit' => ['sepa_debit', PaymentMethod::Ach],
    'a wallet DonorOS has no name for' => ['cashapp', PaymentMethod::Other],
]);

it('leaves a payment intent to the event that owns the payment', function (Closure $prepare, string $reason, array $asked) {
    $stripe = connectStripe();
    $prepare($stripe);
    defaultFund();

    stripeSends('payment_intent.succeeded', StripeEvents::paymentIntent())
        ->assertExactJson(['received' => true, 'status' => 'skipped', 'duplicate' => false]);

    expect(Gift::query()->count())->toBe(0)
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe($reason)
        ->and($stripe->sent())->toBe($asked);
})->with([
    'a Checkout payment' => [
        fn (FakeStripe $stripe) => $stripe->respondWithList('GET /v1/checkout/sessions', StripeEvents::checkoutSession()),
        'A Checkout payment. It is recorded from its session.',
        ['GET /v1/checkout/sessions'],
    ],
    'a subscription payment' => [
        fn (FakeStripe $stripe) => $stripe
            ->respondWithList('GET /v1/checkout/sessions')
            ->respondWithList('GET /v1/invoice_payments', ['id' => 'inpay_1', 'invoice' => StripeEvents::invoice()]),
        'A subscription payment. It is recorded from its invoice.',
        ['GET /v1/checkout/sessions', 'GET /v1/invoice_payments'],
    ],
]);

it('records a one-off invoice from its payment, with the invoice kept as a reference', function () {
    connectStripe()
        ->respondWithList('GET /v1/checkout/sessions')
        ->respondWithList('GET /v1/invoice_payments', ['id' => 'inpay_1', 'invoice' => StripeEvents::invoice(['id' => 'in_7', 'parent' => null])])
        ->respond('GET /v1/charges/ch_1', StripeEvents::charge(['billing_details' => ['email' => null, 'name' => null]]));
    defaultFund();

    stripeSends('payment_intent.succeeded', StripeEvents::paymentIntent())->assertJson(['status' => 'processed']);

    $gift = Gift::query()->sole();

    expect($gift->processor_payment_id)->toBe('pi_1')
        ->and($gift->externalReferences()->orderBy('id')->pluck('external_id')->all())->toBe(['ch_1', 'in_7'])
        ->and($gift->donor->primaryEmail?->email)->toBe('ada@example.org')
        ->and($gift->donor->externalReferences()->pluck('external_id')->all())->toBe(['cus_1']);
});

it('reads the donor from the Stripe customer when the payment carries no email address', function () {
    $stripe = standalonePayment(connectStripe(), ['billing_details' => ['email' => null, 'name' => null]])
        ->respond('GET /v1/customers/cus_8', ['id' => 'cus_8', 'object' => 'customer', 'email' => 'grace@example.org', 'name' => 'Grace Hopper']);
    defaultFund();

    stripeSends('payment_intent.succeeded', StripeEvents::paymentIntent(['customer' => 'cus_8']))->assertJson(['status' => 'processed']);

    $donor = Gift::query()->sole()->donor;

    expect($donor->display_name)->toBe('Grace Hopper')
        ->and($donor->primaryEmail?->email)->toBe('grace@example.org')
        ->and($stripe->sent())->toContain('GET /v1/customers/cus_8');
});

it('knows a returning donor by their Stripe customer, whatever email address they give', function () {
    connectStripe();
    defaultFund();

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession(), 'evt_1')->assertJson(['status' => 'processed']);

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession([
        'id' => 'cs_test_2',
        'payment_intent' => 'pi_2',
        'customer_details' => ['email' => 'countess@example.org', 'name' => 'Countess of Lovelace'],
    ]), 'evt_2')->assertJson(['status' => 'processed']);

    $donor = Constituent::query()->sole();

    expect(Gift::query()->where('donor_id', $donor->id)->count())->toBe(2)
        ->and($donor->display_name)->toBe('Ada Lovelace');
});

it('keeps a payment that names no donor for someone to record by hand', function () {
    standalonePayment(connectStripe(), ['billing_details' => ['email' => null, 'name' => null]]);
    defaultFund();

    stripeSends('payment_intent.succeeded', StripeEvents::paymentIntent())
        ->assertOk()
        ->assertExactJson(['received' => true, 'status' => 'failed', 'duplicate' => false]);

    $event = PaymentWebhookEvent::query()->sole();

    expect($event->status)->toBe(WebhookEventStatus::Failed)
        ->and($event->error)->toBe('The payment names no donor: it has no email address and no name. Record this gift by hand.')
        ->and(Gift::query()->count())->toBe(0)
        ->and(Constituent::query()->count())->toBe(0);
});
