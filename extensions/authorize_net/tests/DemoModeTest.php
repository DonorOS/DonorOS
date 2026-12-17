<?php

declare(strict_types=1);

use App\Filament\Pages\Extensions;
use App\Models\User;
use App\Services\Extensions\ExtensionRegistry;
use App\Services\Payments\PaymentGatewayManager;
use DonorOS\AuthorizeNet\Models\Checkout;
use DonorOS\AuthorizeNet\Testing\AuthorizeNetEvents;
use DonorOS\AuthorizeNet\Testing\FakeAuthorizeNet;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\Fixtures\Demo\BootsInDemoMode;

uses(BootsInDemoMode::class);

/*
 * A public demo reaches no other server. With the extension enabled there,
 * and even with credentials set, it registers no gateway and no route: the
 * demo gateway takes the giving pages, as on any demo.
 */

beforeEach(function () {
    // Nothing leaves a demo: a request fails the test.
    Http::fake();
    FakeAuthorizeNet::connect();
});

it('registers no gateway on a demo, whatever credentials are set', function () {
    $gateways = app(PaymentGatewayManager::class);

    expect(app(ExtensionRegistry::class)->isEnabled('authorize_net'))->toBeTrue()
        ->and($gateways->providers())->not->toContain('authorize_net')
        ->and($gateways->default()->provider())->toBe('demo');
});

it('answers its webhook address as an unknown gateway\'s is answered, and asks Authorize.net nothing', function () {
    $body = AuthorizeNetEvents::body(AuthorizeNetEvents::payment('net.authorize.payment.authcapture.created', '60123456789'));

    $this->call('POST', '/webhooks/authorize_net', content: $body, server: ['HTTP_X_ANET_SIGNATURE' => AuthorizeNetEvents::signature($body)])
        ->assertNotFound();

    $this->assertDatabaseCount('payment_webhook_events', 0);
    Http::assertNothingSent();
});

it('adds no page that would send a visitor to Authorize.net', function () {
    $checkout = Checkout::factory()->create();

    expect(Route::has('authorize-net.checkout'))->toBeFalse();

    $this->get("/authorize-net/checkout/{$checkout->reference}")->assertNotFound();
});

it('says under Settings → Extensions that it is not connected on a demo', function () {
    organizationReadyForReceipts();

    Livewire::actingAs(User::factory()->create())
        ->test(Extensions::class)
        ->assertSeeInOrder(['Payment gateways', 'Authorize.net', 'Active', 'A public demo reaches no payment provider, so it is not connected here.'])
        ->assertDontSeeHtml('settings/extensions/authorize_net');
});
