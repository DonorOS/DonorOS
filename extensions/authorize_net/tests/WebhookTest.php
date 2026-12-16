<?php

declare(strict_types=1);

use App\Exceptions\GatewayUnavailableException;
use App\Models\PaymentWebhookEvent;
use App\Services\Payments\PaymentGatewayManager;
use DonorOS\AuthorizeNet\Models\Checkout;
use DonorOS\AuthorizeNet\Services\EventInterpreter;
use DonorOS\AuthorizeNet\Services\SignatureVerifier;
use DonorOS\AuthorizeNet\Testing\AuthorizeNetEvents;
use DonorOS\AuthorizeNet\Testing\FakeAuthorizeNet;

/*
 * A webhook from Authorize.net: how its signature is checked, what is kept
 * of it, and how it is read back when staff work an event again.
 */

beforeEach(function () {
    $this->authorizeNet = FakeAuthorizeNet::install($this);
    $this->gateway = fn () => app(PaymentGatewayManager::class)->find('authorize_net');
    $this->notification = AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789');
    $this->body = AuthorizeNetEvents::body($this->notification);
});

it('signs as Authorize.net does: HMAC-SHA512 of the body under the Signature Key, in capitals', function () {
    $signature = AuthorizeNetEvents::signature($this->body);

    expect($signature)->toBe('sha512='.strtoupper(hash_hmac('sha512', $this->body, FakeAuthorizeNet::SIGNATURE_KEY)))
        ->and($signature)->toMatch('/^sha512=[0-9A-F]{128}$/');
});

it('accepts the signature however its digits are written', function (Closure $rewrite) {
    $signature = $rewrite(AuthorizeNetEvents::signature($this->body));

    expect((new SignatureVerifier)->isValid($this->body, $signature, FakeAuthorizeNet::SIGNATURE_KEY))->toBeTrue();
})->with([
    'in capitals, as it is sent' => [fn (string $signature) => $signature],
    'in lowercase' => [fn (string $signature) => strtolower($signature)],
    'without the name of the algorithm' => [fn (string $signature) => substr($signature, 7)],
    'with space around it' => [fn (string $signature) => " {$signature} "],
]);

it('refuses a signature that is not this body\'s under this key', function (Closure $signature) {
    expect((new SignatureVerifier)->isValid($this->body, $signature($this->body), FakeAuthorizeNet::SIGNATURE_KEY))->toBeFalse();
})->with([
    'none' => [fn () => null],
    'an empty one' => [fn () => ''],
    'another body\'s' => [fn (string $body) => AuthorizeNetEvents::signature($body.' ')],
    'one made with another key' => [fn (string $body) => AuthorizeNetEvents::signature($body, 'another-signature-key')],
    'one cut short' => [fn (string $body) => substr(AuthorizeNetEvents::signature($body), 0, 100)],
    'one under another algorithm' => [fn (string $body) => 'sha256='.hash_hmac('sha256', $body, FakeAuthorizeNet::SIGNATURE_KEY)],
    'the right digits after something else' => [fn (string $body) => 'x'.AuthorizeNetEvents::signature($body)],
]);

it('verifies nothing with an empty key, even against the signature an empty key would make', function () {
    expect((new SignatureVerifier)->isValid($this->body, 'sha512='.hash_hmac('sha512', $this->body, ''), ''))->toBeFalse();
});

it('refuses a body that is signed and is not a notification', function (string $body) {
    $this->call('POST', '/webhooks/authorize_net', content: $body, server: ['HTTP_X_ANET_SIGNATURE' => AuthorizeNetEvents::signature($body)])
        ->assertStatus(400);

    $this->assertDatabaseCount('payment_webhook_events', 0);
})->with([
    'text' => ['This is not an event.'],
    'a notification with no identifier' => ['{"eventType":"net.authorize.payment.authcapture.created","payload":{"id":"60123456789"}}'],
    'a notification of no kind' => ['{"notificationId":"d0b90b4b-6d5c-4c3e-9b1a-0d2f4d5e6a70","payload":{"id":"60123456789"}}'],
    'an identifier that is not one' => ['{"notificationId":"../../etc/passwd","eventType":"net.authorize.payment.authcapture.created"}'],
]);

it('keeps the event under the notification and what it is about, with the hash of the body and none of the body', function () {
    Checkout::factory()->create();
    $this->authorizeNet->transaction('60123456789');

    $this->authorizeNet->deliver($this->notification)->assertOk();

    $event = PaymentWebhookEvent::query()->sole();

    expect($event->only(['provider', 'external_event_id', 'type', 'payload_hash']))->toBe([
        'provider' => 'authorize_net',
        'external_event_id' => 'd0b90b4b-6d5c-4c3e-9b1a-0d2f4d5e6a70:60123456789',
        'type' => 'net.authorize.payment.authcapture.created',
        'payload_hash' => hash('sha256', $this->body),
    ])
        ->and(json_encode($event->getAttributes()))->not->toContain('LZ6I19');
});

it('reads the time of an event as UTC, and whether it came from a production account', function (string $environment, bool $livemode) {
    config(['app.timezone' => 'America/Chicago']);
    FakeAuthorizeNet::connect(environment: $environment);

    $event = ($this->gateway)()->verifyWebhook($this->body, AuthorizeNetEvents::signature($this->body));

    expect($event->occurredAt->toIso8601String())->toBe('2026-12-16T09:04:05-06:00')
        ->and($event->livemode)->toBe($livemode)
        ->and($event->object)->toBe(['id' => '60123456789']);
})->with([
    'a sandbox account' => ['sandbox', false],
    'a production account' => ['production', true],
]);

it('reads an event back by its identifier, which carries what Authorize.net leaves out', function () {
    $this->authorizeNet->notification($this->notification);

    $event = ($this->gateway)()->retrieveEvent('d0b90b4b-6d5c-4c3e-9b1a-0d2f4d5e6a70:60123456789');

    expect($event->id)->toBe('d0b90b4b-6d5c-4c3e-9b1a-0d2f4d5e6a70:60123456789')
        ->and($event->type)->toBe('net.authorize.payment.authcapture.created')
        ->and($event->object)->toBe(['id' => '60123456789'])
        ->and($this->authorizeNet->sent())->toBe(['GET notifications/d0b90b4b-6d5c-4c3e-9b1a-0d2f4d5e6a70']);
});

it('says why an event cannot be read back, in words safe to show', function (Closure $arrange, string $eventId, string $message) {
    $arrange($this->authorizeNet, $this->notification);

    expect(fn () => ($this->gateway)()->retrieveEvent($eventId))->toThrow(GatewayUnavailableException::class, $message);
})->with([
    'Authorize.net no longer keeps the notification' => [
        fn () => null,
        'd0b90b4b-6d5c-4c3e-9b1a-0d2f4d5e6a70:60123456789',
        'Authorize.net no longer keeps this notification, so it cannot be worked again.',
    ],
    'the credentials are not accepted' => [
        fn () => FakeAuthorizeNet::connect(transactionKey: 'another-transaction-key'),
        'd0b90b4b-6d5c-4c3e-9b1a-0d2f4d5e6a70:60123456789',
        'Authorize.net did not accept the API Login ID and Transaction Key. Check AUTHORIZE_NET_LOGIN_ID, AUTHORIZE_NET_TRANSACTION_KEY, and AUTHORIZE_NET_ENVIRONMENT.',
    ],
    'Authorize.net cannot be reached' => [
        fn (FakeAuthorizeNet $authorizeNet) => $authorizeNet->goOffline(),
        'd0b90b4b-6d5c-4c3e-9b1a-0d2f4d5e6a70:60123456789',
        'Authorize.net could not be reached. Try again shortly.',
    ],
    'the identifier is not one of Authorize.net\'s' => [
        fn () => null,
        'evt_1/../../secrets',
        'This event did not come from Authorize.net, so it cannot be read back.',
    ],
    'the identifier names something that is not a transaction' => [
        fn (FakeAuthorizeNet $authorizeNet, array $notification) => $authorizeNet->notification($notification),
        'd0b90b4b-6d5c-4c3e-9b1a-0d2f4d5e6a70:not-a-number',
        'Authorize.net gave back a different notification from the one asked for.',
    ],
]);
