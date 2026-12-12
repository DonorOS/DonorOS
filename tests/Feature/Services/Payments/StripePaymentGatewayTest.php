<?php

declare(strict_types=1);

use App\Contracts\Payments\Data\GivingLinkRequest;
use App\Contracts\Payments\PaymentGateway;
use App\Enums\GatewayMode;
use App\Enums\RecurringFrequency;
use App\Exceptions\GatewayUnavailableException;
use App\Models\Campaign;
use App\Models\Fund;
use App\Services\Payments\StripePaymentGateway;
use Tests\Fixtures\StripeEvents;

it('is the gateway the application resolves', function () {
    expect(app(PaymentGateway::class))->toBeInstanceOf(StripePaymentGateway::class)
        ->and(app(PaymentGateway::class)->provider())->toBe('stripe');
});

it('reads its mode from the secret key', function (?string $secret, GatewayMode $expected) {
    connectStripe((string) $secret);
    config(['services.stripe.secret' => $secret]);

    expect(app(PaymentGateway::class)->mode())->toBe($expected);
})->with([
    'no key' => [null, GatewayMode::NotConfigured],
    'a blank key' => ['  ', GatewayMode::NotConfigured],
    'a test key' => ['sk_test_51Abc', GatewayMode::Test],
    'a restricted test key' => ['rk_test_51Abc', GatewayMode::Test],
    'a live key' => ['sk_live_51Abc', GatewayMode::Live],
]);

it('says it is not configured without asking Stripe', function () {
    $stripe = connectStripe('');

    $check = app(PaymentGateway::class)->testConnection();

    expect($check->ok)->toBeFalse()
        ->and($check->message)->toBe('Stripe is not configured yet. Set STRIPE_SECRET in the environment.')
        ->and($stripe->sent())->toBe([]);
});

it('confirms a connection that works', function (string $secret, ?string $webhookSecret, string $message) {
    $stripe = connectStripe($secret, $webhookSecret)->respond('GET /v1/balance', ['object' => 'balance', 'livemode' => false]);

    $check = app(PaymentGateway::class)->testConnection();

    expect($check->ok)->toBeTrue()
        ->and($check->message)->toBe($message)
        ->and($stripe->sent())->toBe(['GET /v1/balance']);
})->with([
    'in test mode' => ['sk_test_donoros', StripeEvents::SECRET, 'Connected to Stripe in test mode.'],
    'in live mode' => ['sk_live_donoros', StripeEvents::SECRET, 'Connected to Stripe in live mode.'],
    'with no signing secret' => ['sk_test_donoros', null, 'Connected to Stripe, but webhooks cannot be verified until STRIPE_WEBHOOK_SECRET is set.'],
]);

it('says in plain words why a connection does not work', function (Closure $arrange, string $message) {
    $arrange(connectStripe());

    $check = app(PaymentGateway::class)->testConnection();

    expect($check->ok)->toBeFalse()
        ->and($check->message)->toBe($message);
})->with([
    'a key Stripe does not accept' => [
        fn ($stripe) => $stripe->respond('GET /v1/balance', ['error' => ['type' => 'invalid_request_error', 'message' => 'Invalid API Key provided: sk_test_***oros']], 401),
        'Stripe did not accept the secret key. Check STRIPE_SECRET.',
    ],
    'no route to Stripe' => [fn ($stripe) => $stripe->goOffline(), 'Stripe could not be reached. Check the network and try again.'],
    'an error from Stripe' => [
        fn ($stripe) => $stripe->respond('GET /v1/balance', ['error' => ['type' => 'api_error', 'message' => 'Something went wrong on our end.']], 500),
        'Stripe returned an error: Something went wrong on our end.',
    ],
]);

it('creates a giving link for a one-time gift that carries its fund and campaign', function () {
    $stripe = connectStripe()->respond('POST /v1/payment_links', ['id' => 'plink_1', 'object' => 'payment_link', 'url' => 'https://donate.stripe.com/test_1']);
    $fund = Fund::factory()->create(['name' => 'Scholarship Fund']);
    $campaign = Campaign::factory()->create();

    $link = app(PaymentGateway::class)->createGivingLink(new GivingLinkRequest(5_000, 'USD', $fund, $campaign));

    $metadata = ['fund_id' => (string) $fund->id, 'campaign_id' => (string) $campaign->id];

    expect($link->id)->toBe('plink_1')
        ->and($link->url)->toBe('https://donate.stripe.com/test_1')
        ->and($stripe->sent())->toBe(['POST /v1/payment_links'])
        ->and($stripe->requests[0]['params'])->toEqual([
            'metadata' => $metadata,
            'submit_type' => 'donate',
            'payment_intent_data' => ['metadata' => $metadata],
            'line_items' => [[
                'quantity' => 1,
                'price_data' => ['currency' => 'usd', 'unit_amount' => 5_000, 'product_data' => ['name' => 'Gift to Scholarship Fund']],
            ]],
        ]);
});

it('creates a giving link for a recurring gift', function (RecurringFrequency $frequency, array $recurring) {
    $stripe = connectStripe()->respond('POST /v1/payment_links', ['id' => 'plink_2', 'object' => 'payment_link', 'url' => 'https://donate.stripe.com/test_2']);
    $fund = Fund::factory()->create(['name' => 'General Fund']);

    app(PaymentGateway::class)->createGivingLink(new GivingLinkRequest(2_500, 'USD', $fund, frequency: $frequency));

    expect($stripe->requests[0]['params'])->toEqual([
        'metadata' => ['fund_id' => (string) $fund->id],
        'subscription_data' => ['metadata' => ['fund_id' => (string) $fund->id]],
        'line_items' => [[
            'quantity' => 1,
            'price_data' => ['currency' => 'usd', 'unit_amount' => 2_500, 'product_data' => ['name' => 'Gift to General Fund'], 'recurring' => $recurring],
        ]],
    ]);
})->with([
    'weekly' => [RecurringFrequency::Weekly, ['interval' => 'week', 'interval_count' => 1]],
    'monthly' => [RecurringFrequency::Monthly, ['interval' => 'month', 'interval_count' => 1]],
    'quarterly' => [RecurringFrequency::Quarterly, ['interval' => 'month', 'interval_count' => 3]],
    'annual' => [RecurringFrequency::Annual, ['interval' => 'year', 'interval_count' => 1]],
]);

it('does not ask Stripe for a giving link until it is configured', function () {
    $stripe = connectStripe('');

    expect(fn () => app(PaymentGateway::class)->createGivingLink(new GivingLinkRequest(5_000, 'USD', Fund::factory()->create())))
        ->toThrow(GatewayUnavailableException::class, 'Stripe is not configured yet. Set STRIPE_SECRET in the environment.');

    expect($stripe->sent())->toBe([]);
});

it('reads an event back from Stripe by its identifier', function () {
    $stripe = connectStripe()->respond('GET /v1/events/evt_9', StripeEvents::event('charge.refunded', StripeEvents::charge(['amount_refunded' => 5_000]), 'evt_9'));

    $event = app(PaymentGateway::class)->retrieveEvent('evt_9');

    expect($event->provider)->toBe('stripe')
        ->and($event->id)->toBe('evt_9')
        ->and($event->type)->toBe('charge.refunded')
        ->and($event->livemode)->toBeFalse()
        ->and($event->occurredAt->toDateTimeString())->toBe('2026-12-10 15:00:00')
        ->and($event->object['amount_refunded'])->toBe(5_000)
        ->and($stripe->sent())->toBe(['GET /v1/events/evt_9']);
});

it('names the events it should be sent', function () {
    expect(app(PaymentGateway::class)->handledEvents())->toBe([
        'checkout.session.completed',
        'checkout.session.async_payment_succeeded',
        'payment_intent.succeeded',
        'invoice.paid',
        'invoice.payment_failed',
        'customer.subscription.updated',
        'customer.subscription.deleted',
        'customer.subscription.paused',
        'customer.subscription.resumed',
        'charge.refunded',
        'charge.dispute.funds_withdrawn',
        'charge.dispute.funds_reinstated',
    ]);
});
