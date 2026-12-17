<?php

declare(strict_types=1);

use App\Enums\GatewayMode;
use App\Enums\WebhookEventStatus;
use App\Filament\Pages\Extensions;
use App\Filament\Pages\Settings;
use App\Models\Gift;
use App\Models\PaymentWebhookEvent;
use App\Models\User;
use App\Services\Payments\PaymentGatewayManager;
use DonorOS\AuthorizeNet\Models\Checkout;
use DonorOS\AuthorizeNet\Services\EventInterpreter;
use DonorOS\AuthorizeNet\Testing\AuthorizeNetEvents;
use DonorOS\AuthorizeNet\Testing\FakeAuthorizeNet;
use Livewire\Livewire;

/*
 * Authorize.net under Settings: it is shown with the other gateways, by
 * what its driver says of itself, and has no page of its own.
 */

beforeEach(function () {
    $this->authorizeNet = FakeAuthorizeNet::install($this);
    config(['donoros.payments.gateway' => 'authorize_net']);
    $this->general = defaultFund('General Fund');
    $this->settings = fn () => Livewire::actingAs(User::factory()->create())->test(Settings::class);
});

it('says how to connect Authorize.net, by the names of its own settings', function () {
    FakeAuthorizeNet::connect(loginId: '', transactionKey: '', signatureKey: '');

    expect(app(PaymentGatewayManager::class)->default()->mode())->toBe(GatewayMode::NotConfigured);

    ($this->settings)()
        ->assertSee('Authorize.net is not connected yet, and everything else works without it.')
        ->assertSeeInOrder(['AUTHORIZE_NET_LOGIN_ID', 'AUTHORIZE_NET_TRANSACTION_KEY', 'AUTHORIZE_NET_SIGNATURE_KEY', 'AUTHORIZE_NET_ENVIRONMENT'])
        ->assertSee('then add the address below as a webhook endpoint in Authorize.net.')
        ->assertSee(url('/webhooks/authorize_net'))
        ->assertSeeInOrder([
            'net.authorize.payment.authcapture.created',
            'net.authorize.payment.fraud.approved',
            'net.authorize.payment.refund.created',
            'net.authorize.payment.void.created',
            'net.authorize.customer.subscription.suspended',
            'net.authorize.customer.subscription.terminated',
            'net.authorize.customer.subscription.cancelled',
            'net.authorize.customer.subscription.updated',
        ])
        ->assertDontSee('STRIPE_');
});

it('shows which kind of account it is connected to', function (string $environment, string $mode, string $answer) {
    FakeAuthorizeNet::connect(environment: $environment);

    ($this->settings)()
        ->assertSeeInOrder(['Authorize.net takes the payment.', $mode])
        ->callAction('testConnection')
        ->assertNotified('The connection works');

    expect(app(PaymentGatewayManager::class)->default()->testConnection()->message)->toBe($answer)
        ->and($this->authorizeNet->sent())->toBe(['getMerchantDetailsRequest', 'getMerchantDetailsRequest']);
})->with([
    'a sandbox account' => ['sandbox', 'Test mode', 'Connected to Authorize.net, to a sandbox account.'],
    'a production account' => ['production', 'Live mode', 'Connected to Authorize.net, to a production account.'],
]);

it('warns that events are refused until the Signature Key is set, and names the setting', function () {
    FakeAuthorizeNet::connect(signatureKey: '');

    ($this->settings)()
        ->assertSee('The webhook signing secret is not set, so events are refused.')
        ->assertSeeInOrder(['Set', 'AUTHORIZE_NET_SIGNATURE_KEY', 'in the environment.']);

    expect(app(PaymentGatewayManager::class)->default()->testConnection()->message)
        ->toBe('Connected to Authorize.net, to a sandbox account, but webhooks cannot be verified until AUTHORIZE_NET_SIGNATURE_KEY is set.');
});

it('says why the connection does not work, and shows no credential', function () {
    FakeAuthorizeNet::connect(transactionKey: 'another-transaction-key');

    ($this->settings)()
        ->callAction('testConnection')
        ->assertNotified('Not connected')
        ->assertDontSeeHtml('another-transaction-key')
        ->assertDontSeeHtml(FakeAuthorizeNet::SIGNATURE_KEY);
});

it('says why Authorize.net has no giving link to create', function () {
    ($this->settings)()
        ->callAction('createGivingLink', data: ['amount' => '50', 'fund_id' => $this->general->id])
        ->assertNotified('The link could not be created');

    expect($this->authorizeNet->sent())->toBe([]);
});

it('lets staff work a failed event again from Settings', function () {
    $checkout = Checkout::factory()->create();
    $this->authorizeNet->transaction('60123456789', ['invoiceNumber' => $checkout->reference, 'authAmount' => '19.995']);
    $notification = AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789');
    $this->authorizeNet->deliver($notification)->assertJson(['status' => 'failed']);
    $event = PaymentWebhookEvent::query()->sole();

    // Authorize.net corrects the amount, and still has the notification.
    $this->authorizeNet->transaction('60123456789', ['authAmount' => '19.99'])->notification($notification);

    ($this->settings)()
        ->assertSee('Authorize.net gave an amount with a fraction of a cent for transaction 60123456789.')
        ->callAction('retryEvent', arguments: ['event' => $event->id])
        ->assertNotified('Event processed')
        ->assertSee('Recorded a $19.99 gift from Ada Lovelace to General Fund.');

    expect($event->refresh()->status)->toBe(WebhookEventStatus::Processed)
        ->and(Gift::query()->sole()->amount_cents)->toBe(1_999);
});

it('is listed under Settings → Extensions as active, with no page of its own to configure', function () {
    Livewire::actingAs(User::factory()->create())
        ->test(Extensions::class)
        ->assertSeeInOrder(['Payment gateways', 'Authorize.net', '0.1.0', 'Active', 'Takes gifts by card through Authorize.net, on the payment page Authorize.net hosts.'])
        ->assertDontSee('A public demo reaches no payment provider')
        ->assertDontSeeHtml('settings/extensions/authorize_net');
});

it('is described in the self-hosting guide with every event it should be sent, and as pending verification', function () {
    $guide = (string) file_get_contents(base_path('docs/self-hosting.md'));
    preg_match('/^### Authorize\.net$(.*?)(?=^### )/ms', $guide, $section);
    $events = app(PaymentGatewayManager::class)->default()->handledEvents();

    foreach ($events as $event) {
        expect($section[1])->toContain("   - `{$event}`");
    }

    expect(substr_count($section[1], "\n   - `"))->toBe(count($events))
        ->and($section[1])->toContain('**Pending sandbox verification.**')
        ->and($section[1])->toContain('https://donors.example.org/webhooks/authorize_net');

    foreach (app(PaymentGatewayManager::class)->default()->connectionSettings()->variables as $variable) {
        expect($section[1])->toContain("`{$variable}")
            ->and((string) file_get_contents(base_path('.env.example')))->toContain("\n{$variable}=");
    }
});
