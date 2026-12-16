<?php

declare(strict_types=1);

use App\Contracts\Payments\Data\CheckoutRequest;
use App\Contracts\Payments\Data\GivingDetails;
use App\Enums\RecurringFrequency;
use App\Exceptions\GatewayUnavailableException;
use App\Models\Campaign;
use App\Models\Fund;
use App\Models\GivingPage;
use App\Models\OrganizationSetting;
use App\Services\Payments\PaymentGatewayManager;
use DonorOS\AuthorizeNet\Actions\PruneCheckoutsAction;
use DonorOS\AuthorizeNet\Models\Checkout;
use DonorOS\AuthorizeNet\Testing\FakeAuthorizeNet;
use Illuminate\Console\Scheduling\Event as ScheduledTask;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

/*
 * From a giving page to Authorize.net's payment page: what Authorize.net is
 * asked for, what DonorOS keeps while the donor pays, and the page that
 * sends the donor on.
 */

/**
 * A checkout as a giving page asks a gateway for one.
 */
function authorizeNetCheckoutRequest(mixed ...$changes): CheckoutRequest
{
    return new CheckoutRequest(...[
        'amountCents' => 7_755,
        'currency' => 'USD',
        'description' => 'Gift to Riverbend Community Fund',
        'donorEmail' => 'ada@example.org',
        'successUrl' => 'https://donoros.test/give/spring-appeal/thank-you',
        'cancelUrl' => 'https://donoros.test/give/spring-appeal?canceled=1',
        'fund' => Fund::factory()->create(['name' => 'Scholarship Fund']),
        'details' => new GivingDetails(
            firstName: 'Augusta',
            lastName: 'King',
            addressLine1: '12 Analytical Way',
            addressLine2: 'Flat 2',
            addressCity: 'Springfield',
            addressRegion: 'OR',
            addressPostalCode: '97477',
            addressCountry: 'US',
            feeCoveredCents: 255,
        ),
        ...$changes,
    ]);
}

beforeEach(function () {
    $this->travelTo('2026-12-16 10:00:00');
    $this->authorizeNet = FakeAuthorizeNet::install($this);
    $this->gateway = fn () => app(PaymentGatewayManager::class)->find('authorize_net');
    OrganizationSetting::factory()->create(['name' => 'Riverbend Community Fund']);
});

afterEach(function () {
    expect($this->authorizeNet->unprepared())->toBe([]);
});

it('asks Authorize.net for a payment page for the amount, in the schema\'s order, with bank accounts off', function () {
    $this->authorizeNet->hostedPage('form-token-1');

    $session = ($this->gateway)()->startCheckout(authorizeNetCheckoutRequest());

    $asked = $this->authorizeNet->asked('getHostedPaymentPageRequest');
    $checkout = Checkout::query()->sole();

    expect($session->id)->toBe($checkout->reference)
        ->and($session->url)->toBe(url("/authorize-net/checkout/{$checkout->reference}"))
        ->and($checkout->reference)->toMatch('/^[a-z0-9]{20}$/')
        ->and($asked->text('merchantAuthentication.name'))->toBe(FakeAuthorizeNet::LOGIN_ID)
        ->and($asked->text('transactionRequest.transactionType'))->toBe('authCaptureTransaction')
        ->and($asked->text('transactionRequest.amount'))->toBe('77.55')
        ->and($asked->text('transactionRequest.currencyCode'))->toBe('USD')
        ->and($asked->text('transactionRequest.order.invoiceNumber'))->toBe($checkout->reference)
        ->and($asked->text('transactionRequest.order.description'))->toBe('Gift to Riverbend Community Fund')
        ->and($asked->text('transactionRequest.customer.email'))->toBe('ada@example.org')
        ->and($asked->text('transactionRequest.billTo.firstName'))->toBe('Augusta')
        ->and($asked->text('transactionRequest.billTo.lastName'))->toBe('King')
        ->and($asked->text('transactionRequest.billTo.address'))->toBe('12 Analytical Way Flat 2')
        ->and($asked->text('transactionRequest.billTo.zip'))->toBe('97477')
        ->and($asked->all('hostedPaymentSettings.setting'))->toHaveCount(6);

    $sent = $this->authorizeNet->settings('getHostedPaymentPageRequest');

    expect($sent['hostedPaymentPaymentOptions'])->toBe(['cardCodeRequired' => true, 'showCreditCard' => true, 'showBankAccount' => false])
        ->and($sent['hostedPaymentReturnOptions']['url'])->toBe('https://donoros.test/give/spring-appeal/thank-you')
        ->and($sent['hostedPaymentReturnOptions']['cancelUrl'])->toBe('https://donoros.test/give/spring-appeal?canceled=1')
        ->and($sent['hostedPaymentCustomerOptions']['addPaymentProfile'])->toBeFalse()
        ->and($sent['hostedPaymentOrderOptions']['merchantName'])->toBe('Riverbend Community Fund');
});

it('writes an amount for Authorize.net from integer cents', function (int $cents, string $written) {
    $this->authorizeNet->hostedPage();

    ($this->gateway)()->startCheckout(authorizeNetCheckoutRequest(amountCents: $cents));

    expect($this->authorizeNet->asked('getHostedPaymentPageRequest')->text('transactionRequest.amount'))->toBe($written)
        ->and(Checkout::query()->sole()->amount_cents)->toBe($cents);
})->with([
    [500, '5.00'],
    [1_999, '19.99'],
    [100_001, '1000.01'],
    [123_456_789, '1234567.89'],
]);

it('keeps what the donor said encrypted until the payment is reported', function () {
    $this->authorizeNet->hostedPage('form-token-1');
    $campaign = Campaign::factory()->create();

    ($this->gateway)()->startCheckout(authorizeNetCheckoutRequest(campaign: $campaign));

    $checkout = Checkout::query()->sole();
    $stored = (array) DB::table('ext_authorize_net_checkouts')->sole();

    expect($checkout->only(['amount_cents', 'currency', 'frequency', 'campaign_id', 'description', 'cancel_url', 'form_token']))->toBe([
        'amount_cents' => 7_755,
        'currency' => 'USD',
        'frequency' => null,
        'campaign_id' => $campaign->id,
        'description' => 'Gift to Riverbend Community Fund',
        'cancel_url' => 'https://donoros.test/give/spring-appeal?canceled=1',
        'form_token' => 'form-token-1',
    ])
        ->and($checkout->fund_id)->toBe(Fund::query()->sole()->id)
        ->and($checkout->token_expires_at->toDateTimeString())->toBe('2026-12-16 10:14:00')
        ->and($checkout->donorEmail())->toBe('ada@example.org')
        ->and($checkout->details()?->lastName)->toBe('King')
        ->and($checkout->details()?->feeCoveredCents)->toBe(255)
        ->and($stored['donor'])->not->toContain('ada@example.org')->not->toContain('King')->not->toContain('Analytical')
        ->and($stored['form_token'])->not->toContain('form-token-1')
        ->and($checkout->toArray())->not->toHaveKeys(['donor', 'form_token']);
});

it('sends Authorize.net nothing XML cannot carry, and no more of a name than it takes', function () {
    $this->authorizeNet->hostedPage();

    ($this->gateway)()->startCheckout(authorizeNetCheckoutRequest(
        description: 'Gift to <Riverbend> & Friends'."\u{0B}",
        details: new GivingDetails(firstName: str_repeat('A', 80), lastName: "O'Brien-\u{0}Núñez"),
    ));

    $asked = $this->authorizeNet->asked('getHostedPaymentPageRequest');

    expect($asked->text('transactionRequest.order.description'))->toBe('Gift to <Riverbend> & Friends')
        ->and($asked->text('transactionRequest.billTo.firstName'))->toBe(str_repeat('A', 50))
        ->and($asked->text('transactionRequest.billTo.lastName'))->toBe("O'Brien-Núñez")
        ->and($asked->has('transactionRequest.billTo.address'))->toBeFalse();
});

it('opens the same payment page for the first payment of a recurring gift, and keeps how often it repeats', function () {
    $this->authorizeNet->hostedPage();

    ($this->gateway)()->startCheckout(authorizeNetCheckoutRequest(frequency: RecurringFrequency::Monthly, description: 'Monthly gift to Riverbend Community Fund'));

    $asked = $this->authorizeNet->asked('getHostedPaymentPageRequest');
    $checkout = Checkout::query()->sole();

    // One payment is asked for. The subscription is started once that payment is reported, and not before.
    expect($this->authorizeNet->sent())->toBe(['getHostedPaymentPageRequest'])
        ->and($asked->text('transactionRequest.transactionType'))->toBe('authCaptureTransaction')
        ->and($asked->text('transactionRequest.amount'))->toBe('77.55')
        ->and($asked->text('transactionRequest.order.description'))->toBe('Monthly gift to Riverbend Community Fund')
        ->and($this->authorizeNet->settings('getHostedPaymentPageRequest')['hostedPaymentPaymentOptions'])->toBe(['cardCodeRequired' => true, 'showCreditCard' => true, 'showBankAccount' => false])
        ->and($checkout->frequency)->toBe(RecurringFrequency::Monthly)
        ->and($checkout->isRecurring())->toBeTrue()
        ->and($checkout->only(['subscription_id', 'customer_profile_id', 'subscription_starts_on']))
        ->toBe(['subscription_id' => null, 'customer_profile_id' => null, 'subscription_starts_on' => null]);
});

it('tells a donor that a recurring gift repeats, and how often, before Authorize.net\'s page', function (RecurringFrequency $frequency, string $repeats) {
    $checkout = Checkout::factory()->recurring($frequency)->create(['amount_cents' => 2_500]);

    $this->get("/authorize-net/checkout/{$checkout->reference}")
        ->assertOk()
        ->assertSeeInOrder(['$25.00', $repeats])
        ->assertSee("This gift repeats. Your card is charged $25.00 today and then $25.00 {$repeats}, until you ask Riverbend Community Fund to stop.");
})->with([
    'weekly' => [RecurringFrequency::Weekly, 'each week'],
    'monthly' => [RecurringFrequency::Monthly, 'each month'],
    'quarterly' => [RecurringFrequency::Quarterly, 'every three months'],
    'annual' => [RecurringFrequency::Annual, 'each year'],
]);

it('starts no checkout, and keeps nothing, when Authorize.net gives no payment page', function (Closure $arrange, string $message) {
    $arrange($this->authorizeNet);

    expect(fn () => ($this->gateway)()->startCheckout(authorizeNetCheckoutRequest()))
        ->toThrow(GatewayUnavailableException::class, $message);

    expect(Checkout::query()->count())->toBe(0);
})->with([
    'it refuses the request' => [
        fn (FakeAuthorizeNet $authorizeNet) => $authorizeNet->refuse('getHostedPaymentPageRequest', 'E00013', 'The currency code is invalid.'),
        'Authorize.net refused the request: The currency code is invalid (E00013).',
    ],
    'it answers without a form token' => [
        fn (FakeAuthorizeNet $authorizeNet) => $authorizeNet->respond('getHostedPaymentPageRequest'),
        'Authorize.net did not return a payment page. Try again shortly.',
    ],
    'it cannot be reached' => [
        fn (FakeAuthorizeNet $authorizeNet) => $authorizeNet->goOffline(),
        'Authorize.net could not be reached. Try again shortly.',
    ],
]);

it('tells a donor that giving is not available when Authorize.net cannot be asked, and charges nothing', function () {
    config(['donoros.payments.gateway' => 'authorize_net']);
    $this->authorizeNet->goOffline();
    Fund::factory()->public()->create();
    GivingPage::factory()->create(['slug' => 'spring-appeal']);

    $this->from('/give/spring-appeal')
        ->post('/give/spring-appeal', ['frequency' => 'once', 'amount' => '5000', 'first_name' => 'Augusta', 'last_name' => 'King', 'email' => 'ada@example.org'])
        ->assertRedirect('/give/spring-appeal')
        ->assertSessionHas('giving_unavailable', true);

    expect(Checkout::query()->count())->toBe(0);
});

it('shows a page that posts the form token to Authorize.net, and nothing of this site\'s', function (string $environment, string $paymentPage) {
    FakeAuthorizeNet::connect(environment: $environment);
    $checkout = Checkout::factory()->create(['amount_cents' => 7_755, 'form_token' => 'form-token-1', 'description' => 'Gift to Riverbend Community Fund']);

    $response = $this->get("/authorize-net/checkout/{$checkout->reference}")
        ->assertOk()
        ->assertSee('Riverbend Community Fund')
        ->assertSee('$77.55')
        ->assertSee('Continue to payment')
        ->assertSee('<form method="POST" action="'.$paymentPage.'"', false)
        ->assertSee('<input type="hidden" name="token" value="form-token-1">', false)
        ->assertSee('href="https://donoros.test/give/general?canceled=1"', false)
        ->assertDontSee('name="_token"', false)
        ->assertDontSee('This gift repeats')
        ->assertHeader('Referrer-Policy', 'no-referrer');

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($this->authorizeNet->sent())->toBe([]);
})->with([
    'a sandbox account' => ['sandbox', 'https://test.authorize.net/payment/payment'],
    'a production account' => ['production', 'https://accept.authorize.net/payment/payment'],
]);

it('answers 404 for a checkout that cannot be paid, and shows no form token', function (Closure $arrange, string $heading) {
    $address = $arrange();

    $this->get($address)
        ->assertNotFound()
        ->assertSee($heading)
        ->assertDontSee('name="token"', false)
        ->assertDontSee('form-token', false);
})->with([
    'one whose form token has expired' => [
        fn () => '/authorize-net/checkout/'.Checkout::factory()->create(['token_expires_at' => now()->subSecond()])->reference,
        'This payment page has ended',
    ],
    'one that has been paid' => [
        fn () => '/authorize-net/checkout/'.Checkout::factory()->paid()->create()->reference,
        'This gift has been paid',
    ],
    'one that was never started' => [
        fn () => '/authorize-net/checkout/'.str_repeat('a', 20),
        'This payment page has ended',
    ],
]);

it('answers 404 for an address that is not a checkout\'s, before it reaches a query', function (string $reference) {
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    $this->get("/authorize-net/checkout/{$reference}")->assertNotFound();

    expect($queries)->toBe(0);
})->with([
    'too short' => ['abc123'],
    'capital letters' => [str_repeat('A', 20)],
    'a path' => ['..%2F..%2Fetc%2Fpasswd0000'],
    'too long' => [str_repeat('a', 21)],
]);

it('drops a checkout that was never paid once its payment can no longer arrive, and keeps the rest', function () {
    $paid = Checkout::factory()->paid()->create(['created_at' => now()->subDays(400), 'completed_at' => now()->subDays(400)]);
    $recent = Checkout::factory()->create(['created_at' => now()->subDays(44)]);
    Checkout::factory()->count(2)->create(['created_at' => now()->subDays(46)]);

    expect(app(PruneCheckoutsAction::class)->handle())->toBe(2)
        ->and(Checkout::query()->orderBy('id')->pluck('id')->all())->toBe([$paid->id, $recent->id]);

    $this->artisan('authorize-net:prune')->expectsOutputToContain('0 checkouts were dropped.')->assertSuccessful();
});

it('prunes every day on the scheduler', function () {
    $task = collect(app(Schedule::class)->events())
        ->first(fn (ScheduledTask $task): bool => str_contains((string) $task->command, 'authorize-net:prune'));

    expect($task?->expression)->toBe('40 3 * * *');
});
