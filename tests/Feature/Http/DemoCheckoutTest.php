<?php

declare(strict_types=1);

use App\Enums\GatewayMode;
use App\Enums\GiftStatus;
use App\Enums\WebhookEventStatus;
use App\Filament\Pages\Settings;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GivingPage;
use App\Models\PaymentWebhookEvent;
use App\Models\RecurringPlan;
use App\Models\User;
use App\Services\Payments\DemoPaymentGateway;
use App\Services\Payments\PaymentGatewayManager;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Fixtures\Demo\BootsInDemoMode;
use Tests\Fixtures\FakeStripe;

uses(BootsInDemoMode::class);

/*
 * Giving on a public demo. The demo gateway stands where a payment provider
 * would: a donor is shown a page that takes no payment, and completing it
 * records the gift as a provider's event does.
 */

const DEMO_CHECKOUT = '/demo/checkout/cs_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

/**
 * Give on the Spring Appeal page as Ada Lovelace, and follow the donor to
 * the demo's checkout.
 *
 * @param  array<string, mixed>  $changes
 */
function giveOnTheDemo(array $changes = []): void
{
    Str::createRandomStringsUsing(fn (int $length): string => str_repeat('a', $length));

    test()->post('/give/spring-appeal', [
        'frequency' => 'once',
        'amount' => '5000',
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => 'Ada@Example.org',
        ...$changes,
    ])->assertRedirect(DEMO_CHECKOUT);
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    $this->general = Fund::factory()->create(['name' => 'General Fund']);
    $this->page = GivingPage::factory()->forFund($this->general)->create(['title' => 'Spring Appeal', 'slug' => 'spring-appeal']);

    organizationReadyForReceipts(default_fund_id: $this->general->id);
});

afterEach(fn () => Str::createRandomStringsNormally());

it('uses the demo gateway whatever gateway the environment names, and asks Stripe nothing', function () {
    $stripe = FakeStripe::install();
    $gateway = app(PaymentGatewayManager::class)->default();

    expect($gateway)->toBeInstanceOf(DemoPaymentGateway::class)
        ->and($gateway->mode())->toBe(GatewayMode::Test)
        ->and($gateway->canVerifyWebhooks())->toBeTrue();

    $this->get('/give/spring-appeal')
        ->assertOk()
        ->assertSee('Spring Appeal')
        ->assertSee('This is a demo. The next page asks for no card and takes no payment.')
        ->assertDontSee('You will enter your payment details')
        ->assertDontSee('Online giving is not set up yet');

    expect($stripe->sent())->toBe([]);
});

it('shows a donor a checkout that takes no payment and asks for no card', function () {
    giveOnTheDemo(['cover_fees' => '1']);

    $this->get(DEMO_CHECKOUT)
        ->assertOk()
        ->assertSeeInOrder([
            'Riverbend Community Fund',
            'Demo checkout',
            '$51.81',
            'Gift to Riverbend Community Fund',
            'This demo takes no payment and asks for no card.',
            'Complete the demo gift',
            'Go back without giving',
        ])
        ->assertDontSeeHtml('type="tel"')
        ->assertDontSeeHtml('autocomplete="cc-');

    expect(Gift::query()->count())->toBe(0);
});

it('records the gift when the donor completes the checkout, and thanks them', function () {
    giveOnTheDemo();

    $this->post(DEMO_CHECKOUT)->assertRedirect('/give/spring-appeal/thank-you');

    $gift = Gift::query()->sole();
    $event = PaymentWebhookEvent::query()->sole();

    expect($gift->status)->toBe(GiftStatus::Posted)
        ->and($gift->amount_cents)->toBe(5_000)
        ->and($gift->giving_page_id)->toBe($this->page->id)
        ->and($gift->designations()->sole()->fund_id)->toBe($this->general->id)
        ->and($gift->donor->only(['first_name', 'last_name']))->toBe(['first_name' => 'Ada', 'last_name' => 'Lovelace'])
        ->and($gift->donor->primaryEmail?->email)->toBe('ada@example.org')
        ->and($event->provider)->toBe('demo')
        ->and($event->status)->toBe(WebhookEventStatus::Processed)
        ->and($event->summary)->toBe('Recorded a $50.00 gift from Ada Lovelace to General Fund.');
});

it('records a gift once when its checkout is completed twice', function () {
    giveOnTheDemo();

    $this->post(DEMO_CHECKOUT)->assertRedirect('/give/spring-appeal/thank-you');
    $this->post(DEMO_CHECKOUT)->assertRedirect('/give/spring-appeal/thank-you');

    expect(Gift::query()->count())->toBe(1)
        ->and(Constituent::query()->count())->toBe(1)
        ->and(PaymentWebhookEvent::query()->count())->toBe(1);
});

it('keeps the checkout open when a rule refuses the gift, and files the event as failed', function () {
    giveOnTheDemo();
    $this->general->forceFill(['archived_at' => now()])->save();

    $this->followingRedirects()
        ->post(DEMO_CHECKOUT)
        ->assertOk()
        ->assertSeeInOrder(['Demo checkout', 'The gift could not be recorded.', 'Complete the demo gift']);

    $event = PaymentWebhookEvent::query()->sole();

    expect(Gift::query()->count())->toBe(0)
        ->and($event->status)->toBe(WebhookEventStatus::Failed)
        ->and($event->error)->toBe('Choose a default fund in Settings. A payment that names no fund is recorded to it.');
});

it('starts a monthly plan when the donor chose to give every month', function () {
    giveOnTheDemo(['frequency' => 'monthly', 'amount' => '2500']);

    $this->get(DEMO_CHECKOUT)->assertSeeInOrder(['$25.00', 'Monthly gift to Riverbend Community Fund']);
    $this->post(DEMO_CHECKOUT)->assertRedirect('/give/spring-appeal/thank-you');

    $plan = RecurringPlan::query()->sole();
    $first = Gift::query()->sole();

    expect($plan->amount_cents)->toBe(2_500)
        ->and($plan->fund_id)->toBe($this->general->id)
        ->and($plan->giving_page_id)->toBe($this->page->id)
        ->and($plan->next_charge_on?->toDateString())->toBe('2027-01-12')
        ->and($first->recurring_plan_id)->toBe($plan->id)
        ->and($first->amount_cents)->toBe(2_500);
});

it('answers 404 for a checkout that was never started or has ended, and records nothing', function (Closure $arrange) {
    $arrange();

    $this->get(DEMO_CHECKOUT)->assertNotFound()->assertSeeInOrder(['This checkout has ended', 'Nothing was charged.']);
    $this->post(DEMO_CHECKOUT)->assertNotFound();

    expect(Gift::query()->count())->toBe(0)
        ->and(PaymentWebhookEvent::query()->count())->toBe(0);
})->with([
    'never started' => [fn () => null],
    'started more than thirty minutes ago' => [function () {
        giveOnTheDemo();
        test()->travel(31)->minutes();
    }],
]);

it('refuses an event sent to the demo gateway\'s webhook from outside', function (?string $signature) {
    $payload = (string) json_encode([
        'id' => 'evt_forged',
        'type' => DemoPaymentGateway::PAYMENT_SUCCEEDED,
        'created' => now()->getTimestamp(),
        'data' => ['id' => 'cs_forged', 'amount_cents' => 500_000, 'currency' => 'USD', 'donor_email' => 'mallory@example.org', 'metadata' => ['fund_id' => (string) $this->general->id]],
    ]);

    $this->call('POST', '/webhooks/demo', content: $payload, server: array_filter([
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_DONOROS_DEMO_SIGNATURE' => $signature,
    ]))->assertStatus(400);

    expect(Gift::query()->count())->toBe(0)
        ->and(PaymentWebhookEvent::query()->count())->toBe(0);
})->with([
    'not signed' => [null],
    'signed with a key that is not the application\'s' => [hash_hmac('sha256', '{}', 'not-the-key')],
]);

it('names the demo gateway in Settings, where its connection can be tried', function () {
    Livewire::actingAs(User::factory()->create())
        ->test(Settings::class)
        ->assertSeeInOrder(['Payments and integrations', 'Demo gateway takes the payment.', 'Test mode'])
        ->assertDontSee('STRIPE_SECRET')
        ->callAction('testConnection')
        ->assertNotified('The connection works');
});

it('says why the demo gateway has no giving link to create', function () {
    Livewire::actingAs(User::factory()->create())
        ->test(Settings::class)
        ->callAction('createGivingLink', data: ['amount' => '50', 'fund_id' => $this->general->id])
        ->assertNotified('The link could not be created');
});
