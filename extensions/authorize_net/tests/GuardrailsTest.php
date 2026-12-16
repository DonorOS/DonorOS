<?php

declare(strict_types=1);

use App\Contracts\Payments\Data\CheckoutRequest;
use App\Contracts\Payments\Data\GivingDetails;
use App\Contracts\Payments\Data\PaymentSucceeded;
use App\Models\Fund;
use App\Models\OrganizationSetting;
use App\Services\Payments\PaymentGatewayManager;
use DonorOS\AuthorizeNet\Actions\PruneCheckoutsAction;
use DonorOS\AuthorizeNet\Models\Checkout;
use DonorOS\AuthorizeNet\Services\EventInterpreter;
use DonorOS\AuthorizeNet\Testing\AuthorizeNetEvents;
use DonorOS\AuthorizeNet\Testing\FakeAuthorizeNet;

/*
 * The rules of RFC 002 the extension is held to: it writes to no table but
 * its own, and it reaches the core only through the public seams.
 */

it('writes to no table but its own', function () {
    $this->travelTo('2026-12-16 10:00:00');
    $authorizeNet = FakeAuthorizeNet::install($this)->hostedPage();

    // What the core does first is the core's own work.
    OrganizationSetting::factory()->create();
    $request = new CheckoutRequest(
        amountCents: 5_000,
        currency: 'USD',
        description: 'Gift to the General Fund',
        donorEmail: 'ada@example.org',
        successUrl: 'https://donoros.test/give/general/thank-you',
        cancelUrl: 'https://donoros.test/give/general?canceled=1',
        fund: Fund::factory()->create(),
        details: new GivingDetails(firstName: 'Ada', lastName: 'Lovelace'),
    );

    $written = expectWritesOnlyTo('ext_authorize_net_', function () use ($authorizeNet, $request): void {
        // Everything the extension does, from a checkout's first minute to its last.
        $gateway = app(PaymentGatewayManager::class)->find('authorize_net');
        $gateway->testConnection();

        // One checkout is paid: the driver reads the payment, and the core records the gift.
        $session = $gateway->startCheckout($request);
        $this->get($session->url)->assertOk();
        $authorizeNet->transaction('60123456789', ['invoiceNumber' => $session->id]);
        $body = AuthorizeNetEvents::body(AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789'));
        expect($gateway->interpret($gateway->verifyWebhook($body, AuthorizeNetEvents::signature($body))))->toBeInstanceOf(PaymentSucceeded::class);

        // Another is abandoned, and pruned in time.
        $gateway->startCheckout($request);
        $this->travel(46)->days();
        expect(app(PruneCheckoutsAction::class)->handle())->toBe(1);
    });

    expect(array_values(array_unique($written)))->toBe(['ext_authorize_net_checkouts'])
        ->and(count($written))->toBe(4)
        ->and(Checkout::query()->sole()->isCompleted())->toBeTrue();
});

it('names every table in its migrations with its own prefix, and binds no core table', function () {
    $migrations = glob(__DIR__.'/../database/migrations/*.php') ?: [];
    $source = implode("\n", array_map(fn (string $file): string => (string) file_get_contents($file), $migrations));

    preg_match_all('/Schema::\w+\(\s*[\'"]([^\'"]+)[\'"]/', $source, $tables);
    preg_match_all('/->constrained\(\s*[\'"]([^\'"]+)[\'"]\)->(\w+)\(/', $source, $keys, PREG_SET_ORDER);

    expect($migrations)->toHaveCount(1)
        ->and(array_values(array_unique($tables[1])))->toBe(['ext_authorize_net_checkouts'])
        ->and(array_map(fn (array $key): array => [$key[1], $key[2]], $keys))->toBe([['funds', 'nullOnDelete'], ['campaigns', 'nullOnDelete']]);
});

it('passes the check DonorOS runs on every extension', function () {
    $this->artisan('donoros:extension:check authorize_net')->assertSuccessful();
});

arch('the extension declares strict types')
    ->expect('DonorOS\AuthorizeNet')
    ->toUseStrictTypes();

arch('the extension\'s classes are final')
    ->expect('DonorOS\AuthorizeNet')
    ->classes()
    ->toBeFinal();

arch('nothing in the extension reaches for a payment SDK, or for the environment outside its configuration')
    ->expect('DonorOS\AuthorizeNet')
    ->not->toUse(['Stripe', 'net\authorize', 'env']);
