<?php

declare(strict_types=1);

use App\Enums\GatewayMode;
use App\Enums\WebhookEventStatus;
use App\Filament\Pages\Settings;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\PaymentWebhookEvent;
use App\Models\User;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Fixtures\StripeEvents;

/**
 * The Settings page, with its Payments and integrations section, opened by
 * a signed-in member of staff.
 */
function openPaymentSettings(): Testable
{
    return Livewire::actingAs(User::factory()->create())->test(Settings::class);
}

/**
 * A Checkout payment that Stripe delivered before a default fund was set,
 * so it failed.
 */
function eventAwaitingAFund(): PaymentWebhookEvent
{
    stripeSends('checkout.session.completed', StripeEvents::checkoutSession())->assertJson(['status' => 'failed']);

    return PaymentWebhookEvent::query()->sole();
}

it('shows that Stripe is not connected, and how to connect it, before any key is set', function () {
    $stripe = connectStripe('', null);
    config(['app.url' => 'http://crm.riverbend.example']);
    URL::forceRootUrl('http://crm.riverbend.example');

    openPaymentSettings()
        ->assertOk()
        ->assertSee('Payments and integrations')
        ->assertSee('Not configured')
        ->assertSee('Stripe is not connected yet, and everything else works without it.')
        ->assertSeeInOrder(['To connect,', 'STRIPE_SECRET', 'and', 'STRIPE_WEBHOOK_SECRET', 'in the environment'])
        ->assertSee('http://crm.riverbend.example/webhooks/stripe')
        ->assertSee('checkout.session.completed')
        ->assertSee('No event has been received yet.')
        ->assertActionVisible('testConnection')
        ->assertActionHidden('createGivingLink')
        ->assertDontSee('Create a giving link');

    expect($stripe->sent())->toBe([]);
});

it('shows the mode the secret key is for', function (string $secret, string $mode) {
    connectStripe($secret);

    openPaymentSettings()
        ->assertSee($mode)
        ->assertDontSee('Not configured')
        ->assertDontSee('Stripe is not connected yet')
        ->assertDontSee('The webhook signing secret is not set')
        ->assertActionVisible('createGivingLink')
        ->assertSee('Create a giving link');
})->with([
    'a test key' => ['sk_test_donoros', 'Test mode'],
    'a live key' => ['sk_live_donoros', 'Live mode'],
]);

it('warns that events are refused while the signing secret is missing', function () {
    connectStripe(webhookSecret: null);

    openPaymentSettings()
        ->assertSee('Test mode')
        ->assertSee('The webhook signing secret is not set, so events are refused.')
        ->assertSeeInOrder(['Set', 'STRIPE_WEBHOOK_SECRET', 'in the environment.']);
});

it('describes connecting another gateway without naming Stripe or its settings', function () {
    chooseNorthwind(GatewayMode::NotConfigured);

    openPaymentSettings()
        ->assertSee('Northwind Pay is not connected yet, and everything else works without it.')
        ->assertSee('set its keys in the environment as its documentation describes')
        ->assertSee('then add the address below as a webhook endpoint in Northwind Pay.')
        ->assertSee(url('/webhooks/northwind'))
        ->assertSee('payment.completed')
        ->assertDontSee('Stripe')
        ->assertDontSee('STRIPE_');
});

it('warns that another gateway has no signing secret without naming a Stripe setting', function () {
    chooseNorthwind(hasSigningSecret: false);

    openPaymentSettings()
        ->assertSee('The webhook signing secret is not set, so events are refused.')
        ->assertSee('Set it in the environment as the documentation for Northwind Pay describes.')
        ->assertDontSee('Stripe')
        ->assertDontSee('STRIPE_');
});

it('shows the gateway that was left, beside the one in use, while it is still connected', function () {
    connectStripe();
    chooseNorthwind();

    openPaymentSettings()
        ->assertSee('A payment gateway takes each payment.')
        ->assertSeeInOrder([
            'Northwind Pay',
            'The giving pages hand donors to this gateway.',
            url('/webhooks/northwind'),
            'Stripe',
            'Still connected. Recurring gifts that began here, and refunds of its gifts, are recorded as they arrive.',
            url('/webhooks/stripe'),
        ])
        ->assertSeeHtml('data-gateway="northwind"')
        ->assertSeeHtml('data-gateway="stripe"');
});

it('says nothing of which gateway is in use while there is only one', function () {
    connectStripe();

    openPaymentSettings()
        ->assertSee('Stripe takes the payment.')
        ->assertDontSeeHtml('data-gateway-role')
        ->assertDontSeeHtml('data-gateway="northwind"');
});

it('tests the connection of the gateway that was asked about', function () {
    $stripe = connectStripe()->respond('GET /v1/balance', ['object' => 'balance']);
    chooseNorthwind();

    openPaymentSettings()
        ->callAction('testConnection', arguments: ['provider' => 'northwind'])
        ->assertNotified('The connection works');

    expect($stripe->sent())->toBe([]);

    openPaymentSettings()
        ->callAction('testConnection', arguments: ['provider' => 'stripe'])
        ->assertNotified('The connection works');

    expect($stripe->sent())->toBe(['GET /v1/balance']);
});

it('answers not found when asked to test a gateway that is not registered', function () {
    connectStripe();

    openPaymentSettings()
        ->call('mountAction', 'testConnection', ['provider' => 'paywell'])
        ->assertNotFound();
});

it('tests the connection and says what Stripe answered', function (Closure $arrange, string $title, array $asked) {
    $stripe = $arrange();

    openPaymentSettings()
        ->callAction('testConnection')
        ->assertNotified($title);

    expect($stripe->sent())->toBe($asked);
})->with([
    'not configured' => [fn () => connectStripe('', null), 'Not connected', []],
    'a key that works' => [
        fn () => connectStripe()->respond('GET /v1/balance', ['object' => 'balance']),
        'The connection works',
        ['GET /v1/balance'],
    ],
    'a key Stripe does not accept' => [
        fn () => connectStripe()->respond('GET /v1/balance', ['error' => ['type' => 'invalid_request_error', 'message' => 'Invalid API Key provided']], 401),
        'Not connected',
        ['GET /v1/balance'],
    ],
    'no route to Stripe' => [fn () => connectStripe()->goOffline(), 'Not connected', ['GET /v1/balance']],
]);

it('lists recent webhook activity, newest first, with what each event came to', function () {
    connectStripe();
    PaymentWebhookEvent::factory()->processed('Recorded a $50.00 gift from Ada Lovelace to General Fund.')
        ->create(['type' => 'checkout.session.completed', 'received_at' => '2026-12-10 09:00:00']);
    PaymentWebhookEvent::factory()->skipped('DonorOS does not act on this event.')
        ->create(['type' => 'customer.created', 'received_at' => '2026-12-10 10:00:00']);
    PaymentWebhookEvent::factory()->failed('Choose a default fund in Settings.')
        ->create(['type' => 'invoice.paid', 'received_at' => '2026-12-10 11:00:00']);

    openPaymentSettings()
        ->assertDontSee('No event has been received yet.')
        ->assertSee('1 event needs attention')
        ->assertSeeInOrder([
            'Dec 10, 11:00 am',
            'invoice.paid',
            'Choose a default fund in Settings.',
            'Failed',
            'Dec 10, 10:00 am',
            'customer.created',
            'DonorOS does not act on this event.',
            'Skipped',
            'Dec 10, 9:00 am',
            'checkout.session.completed',
            'Recorded a $50.00 gift from Ada Lovelace to General Fund.',
            'Succeeded',
        ]);
});

it('names the gateway of each event once more than one is connected', function () {
    connectStripe();
    chooseNorthwind();
    PaymentWebhookEvent::factory()->processed('Recorded a $25.00 monthly gift.')
        ->create(['provider' => 'stripe', 'type' => 'invoice.paid', 'received_at' => '2026-12-10 09:00:00']);
    PaymentWebhookEvent::factory()->processed('Recorded a $75.00 gift.')
        ->create(['provider' => 'northwind', 'type' => 'payment.completed', 'received_at' => '2026-12-10 10:00:00']);

    openPaymentSettings()
        ->assertSeeInOrder(['Gateway', 'Event', 'Result'])
        ->assertSeeInOrder(['Dec 10, 10:00 am', 'Northwind Pay', 'payment.completed', 'Dec 10, 9:00 am', 'Stripe', 'invoice.paid']);
});

it('names the gateway of an event from one that is no longer shown, as it was stored', function () {
    connectStripe();
    PaymentWebhookEvent::factory()->processed('Recorded a $40.00 gift.')->create(['provider' => 'paywell', 'type' => 'payment.completed']);

    openPaymentSettings()
        ->assertSeeHtml('data-event-gateway')
        ->assertSeeInOrder(['Gateway', 'paywell', 'payment.completed']);
});

it('leaves the gateway out of the activity while every event is from the one in use', function () {
    connectStripe();
    PaymentWebhookEvent::factory()->processed()->create(['type' => 'invoice.paid']);

    openPaymentSettings()
        ->assertSee('invoice.paid')
        ->assertDontSeeHtml('data-event-gateway');
});

it('shows only the latest events', function () {
    connectStripe();
    PaymentWebhookEvent::factory()->processed('The oldest event.')->create(['received_at' => '2026-12-01 09:00:00']);
    PaymentWebhookEvent::factory()->count(12)->processed('A later event.')->create(['received_at' => '2026-12-10 09:00:00']);

    openPaymentSettings()
        ->assertSee('A later event.')
        ->assertDontSee('The oldest event.');
});

it('retries a failed event and records the gift', function () {
    $stripe = connectStripe();
    $event = eventAwaitingAFund();
    defaultFund('General Fund');
    $stripe->respond('GET /v1/events/evt_1', StripeEvents::event('checkout.session.completed', StripeEvents::checkoutSession()));

    openPaymentSettings()
        ->assertSee('Choose a default fund in Settings.')
        ->callAction('retryEvent', arguments: ['event' => $event->id])
        ->assertNotified('Event processed')
        ->assertSee('Recorded a $50.00 gift from Ada Lovelace to General Fund.')
        ->assertDontSee('event needs attention');

    expect($event->refresh()->status)->toBe(WebhookEventStatus::Processed)
        ->and(Gift::query()->count())->toBe(1);
});

it('says so when a retried event fails again', function () {
    $stripe = connectStripe();
    $event = eventAwaitingAFund();
    $stripe->respond('GET /v1/events/evt_1', StripeEvents::event('checkout.session.completed', StripeEvents::checkoutSession()));

    openPaymentSettings()
        ->callAction('retryEvent', arguments: ['event' => $event->id])
        ->assertNotified('The event failed again');

    expect($event->refresh()->status)->toBe(WebhookEventStatus::Failed)
        ->and($event->attempts)->toBe(2)
        ->and(Gift::query()->count())->toBe(0);
});

it('says why an event cannot be retried', function (Closure $arrange) {
    $stripe = connectStripe();
    $event = $arrange($stripe);
    $attempts = $event->attempts;

    openPaymentSettings()
        ->callAction('retryEvent', arguments: ['event' => $event->id])
        ->assertNotified('The event could not be retried');

    expect($event->refresh()->attempts)->toBe($attempts)
        ->and(Gift::query()->count())->toBe(0);
})->with([
    'an event already dealt with' => [fn () => PaymentWebhookEvent::factory()->processed()->create()],
    'Stripe cannot be reached' => [function ($stripe) {
        $event = eventAwaitingAFund();
        $stripe->goOffline();

        return $event;
    }],
]);

it('creates a giving link and shows it to copy', function () {
    $stripe = connectStripe()->respond('POST /v1/payment_links', ['id' => 'plink_1', 'object' => 'payment_link', 'url' => 'https://donate.stripe.com/test_1']);
    $fund = defaultFund('General Fund');

    openPaymentSettings()
        ->assertDontSee('Giving link')
        ->callAction('createGivingLink', data: ['amount' => '25.00', 'frequency' => 'monthly', 'fund_id' => $fund->id])
        ->assertHasNoFormErrors()
        ->assertNotified('Giving link created')
        ->assertSet('givingLinkUrl', 'https://donate.stripe.com/test_1')
        ->assertSee('https://donate.stripe.com/test_1');

    expect($stripe->sent())->toBe(['POST /v1/payment_links'])
        ->and($stripe->requests[0]['params']['line_items'][0]['price_data'])->toEqual([
            'currency' => 'usd',
            'unit_amount' => 2_500,
            'product_data' => ['name' => 'Gift to General Fund'],
            'recurring' => ['interval' => 'month', 'interval_count' => 1],
        ])
        ->and($stripe->requests[0]['params']['subscription_data'])->toEqual(['metadata' => ['fund_id' => (string) $fund->id]]);
});

it('offers the default fund for a giving link and asks for an amount', function () {
    $stripe = connectStripe();
    $fund = defaultFund('General Fund');
    Fund::factory()->archived()->create(['name' => 'Closed Fund']);

    openPaymentSettings()
        ->mountAction('createGivingLink')
        ->assertSchemaStateSet(['fund_id' => $fund->id, 'frequency' => null])
        ->callMountedAction()
        ->assertHasFormErrors(['amount' => 'required']);

    expect($stripe->sent())->toBe([]);
});

it('says why a giving link could not be created', function () {
    connectStripe()->goOffline();
    $fund = defaultFund();

    openPaymentSettings()
        ->callAction('createGivingLink', data: ['amount' => '25.00', 'fund_id' => $fund->id])
        ->assertNotified('The link could not be created')
        ->assertSet('givingLinkUrl', null);
});
