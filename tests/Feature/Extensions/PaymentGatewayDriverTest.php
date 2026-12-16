<?php

declare(strict_types=1);

use App\Contracts\Payments\PaymentGateway;
use App\Enums\GiftStatus;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GivingPage;
use App\Services\Imports\ImportMatcher;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\Payments\StripePaymentGateway;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\FakeGateway;

/*
 * A payment gateway from outside the core is registered by name. From there
 * the core treats it as it treats Stripe: the giving pages hand a donor to
 * it, and its webhooks are verified, recorded once, and posted to the ledger.
 */

/**
 * Deliver a Northwind Pay event to its webhook address.
 *
 * @param  array<string, mixed>  $data
 */
function northwindSends(string $type, array $data, string $id = 'nwe_1', ?string $signature = null): TestResponse
{
    $payload = (string) json_encode(['id' => $id, 'type' => $type, 'created' => '2026-12-10T15:00:00Z', 'data' => $data]);

    return test()->call(
        'POST',
        '/webhooks/northwind',
        server: ['HTTP_X_NORTHWIND_SIGNATURE' => $signature ?? FakeGateway::sign($payload), 'CONTENT_TYPE' => 'application/json'],
        content: $payload,
    );
}

/**
 * A payment of $75.00 from Grace Hopper.
 *
 * @return array<string, mixed>
 */
function northwindPayment(): array
{
    return [
        'payment_id' => 'nwp_1',
        'amount_cents' => 7_500,
        'currency' => 'USD',
        'customer_id' => 'nwcus_1',
        'email' => 'grace@example.org',
        'name' => 'Grace Hopper',
    ];
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    $this->general = Fund::factory()->create(['name' => 'General Fund']);
    organizationReadyForReceipts(default_fund_id: $this->general->id);

    // What an extension's service provider does to add a gateway.
    $this->northwind = new FakeGateway;
    app(PaymentGatewayManager::class)->extend('northwind', fn (): PaymentGateway => $this->northwind);
});

it('finds a registered gateway by name beside the core\'s own', function () {
    $gateways = app(PaymentGatewayManager::class);

    expect($gateways->providers())->toBe(['stripe', 'northwind'])
        ->and($gateways->find('northwind'))->toBe($this->northwind)
        ->and($gateways->find('stripe'))->toBeInstanceOf(StripePaymentGateway::class)
        ->and($gateways->find('unknown'))->toBeNull()
        ->and($gateways->webhookUrl($this->northwind))->toBe(url('/webhooks/northwind'));
});

it('keeps Stripe as the gateway donors are handed to until another is chosen', function () {
    expect(app(PaymentGateway::class))->toBeInstanceOf(StripePaymentGateway::class);

    config(['donoros.payments.gateway' => 'northwind']);

    expect(app(PaymentGateway::class))->toBe($this->northwind);
});

it('says which gateway is missing when the one chosen is not registered', function () {
    config(['donoros.payments.gateway' => 'paywell']);

    expect(fn () => app(PaymentGateway::class))
        ->toThrow(InvalidArgumentException::class, 'No payment gateway is registered as [paywell]. Check DONOROS_PAYMENT_GATEWAY.');
});

it('says that no gateway is chosen when the setting holds none', function (mixed $setting) {
    config(['donoros.payments.gateway' => $setting]);

    expect(fn () => app(PaymentGateway::class))
        ->toThrow(InvalidArgumentException::class, 'No payment gateway is chosen. Set DONOROS_PAYMENT_GATEWAY to the name of one.');
})->with(['nothing' => [null], 'an empty name' => ['']]);

it('refuses the name that imported records keep their earlier identifiers under', function () {
    expect(fn () => app(PaymentGatewayManager::class)->extend(ImportMatcher::SOURCE, fn (): PaymentGateway => new FakeGateway(ImportMatcher::SOURCE)))
        ->toThrow(InvalidArgumentException::class, '[legacy_import] is the name imported records keep their earlier identifiers under.');

    expect(app(PaymentGatewayManager::class)->providers())->not->toContain(ImportMatcher::SOURCE);
});

it('refuses a name that could not end a webhook address', function (string $name) {
    expect(fn () => app(PaymentGatewayManager::class)->extend($name, fn (): PaymentGateway => new FakeGateway($name)))
        ->toThrow(InvalidArgumentException::class, "[{$name}] does not.");
})->with(['North Wind', 'north/wind', 'Northwind', '', 'a_name_longer_than_the_thirty_two_characters_kept']);

it('refuses a driver that stores gifts under another name than its own', function () {
    app(PaymentGatewayManager::class)->extend('paywell', fn (): PaymentGateway => new FakeGateway('northwind'));

    expect(fn () => app(PaymentGatewayManager::class)->find('paywell'))
        ->toThrow(LogicException::class, 'The gateway registered as [paywell] answers to [northwind].');
});

it('hands a donor on a giving page to the gateway that was chosen', function () {
    config(['donoros.payments.gateway' => 'northwind']);
    GivingPage::factory()->create(['slug' => 'spring-appeal']);

    $this->post('/give/spring-appeal', [
        'frequency' => 'once',
        'amount' => '5000',
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => 'ada@example.org',
        'cover_fees' => '1',
    ])->assertRedirect('https://pay.northwind.test/c/nwc_1');

    expect($this->northwind->checkouts)->toHaveCount(1)
        // $50.00 and the gateway's own fee of 2.5% and 25 cents, grossed up.
        ->and($this->northwind->checkouts[0]->amountCents)->toBe(5_154)
        ->and($this->northwind->checkouts[0]->donorEmail)->toBe('ada@example.org')
        ->and($this->northwind->checkouts[0]->fund->is($this->general))->toBeTrue()
        ->and($this->northwind->checkouts[0]->details->feeCoveredCents)->toBe(154);
    $this->assertDatabaseCount('gifts', 0);
});

it('records a gift from the gateway\'s webhook, under the gateway\'s name', function () {
    northwindSends('payment.completed', northwindPayment())
        ->assertOk()
        ->assertJson(['received' => true, 'status' => 'processed', 'duplicate' => false]);

    $gift = Gift::query()->sole();
    $donor = Constituent::query()->sole();

    expect($gift->only(['amount_cents', 'currency', 'processor', 'processor_payment_id', 'status']))->toBe([
        'amount_cents' => 7_500,
        'currency' => 'USD',
        'processor' => 'northwind',
        'processor_payment_id' => 'nwp_1',
        'status' => GiftStatus::Posted,
    ])
        ->and($gift->gift_date->toDateString())->toBe('2026-12-10')
        ->and($gift->donor_id)->toBe($donor->id)
        ->and($donor->display_name)->toBe('Grace Hopper')
        ->and($gift->designations->sole()->fund_id)->toBe($this->general->id);
    $this->assertDatabaseHas('payment_webhook_events', [
        'provider' => 'northwind',
        'external_event_id' => 'nwe_1',
        'type' => 'payment.completed',
        'payload_hash' => hash('sha256', (string) json_encode(['id' => 'nwe_1', 'type' => 'payment.completed', 'created' => '2026-12-10T15:00:00Z', 'data' => northwindPayment()])),
    ]);
});

it('records a payment once, however often the gateway reports it', function () {
    northwindSends('payment.completed', northwindPayment())->assertJson(['status' => 'processed']);
    northwindSends('payment.completed', northwindPayment())->assertJson(['duplicate' => true]);
    northwindSends('payment.completed', northwindPayment(), 'nwe_2')->assertJson(['status' => 'skipped']);

    $this->assertDatabaseCount('gifts', 1);
});

it('refuses a webhook the gateway did not sign, and reads none of it', function () {
    northwindSends('payment.completed', northwindPayment(), signature: 'forged')->assertStatus(400);

    $this->assertDatabaseCount('gifts', 0);
    $this->assertDatabaseCount('payment_webhook_events', 0);
});

it('keeps each gateway to its own address', function () {
    $payload = (string) json_encode(['id' => 'nwe_1', 'type' => 'payment.completed', 'created' => '2026-12-10T15:00:00Z', 'data' => northwindPayment()]);

    $this->call('POST', '/webhooks/paywell', content: $payload)->assertNotFound();

    $this->assertDatabaseCount('payment_webhook_events', 0);
});
