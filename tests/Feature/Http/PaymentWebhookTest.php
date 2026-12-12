<?php

declare(strict_types=1);

use App\Enums\PaymentMethod;
use App\Enums\WebhookEventStatus;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\PaymentWebhookEvent;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Stripe\Exception\UnexpectedValueException;
use Tests\Fixtures\StripeEvents;

/**
 * Post a Checkout event to the webhook with a signature of the test's own
 * making. `null` sends no signature at all.
 */
function postToWebhook(string $payload, ?string $signature): TestResponse
{
    return test()->call('POST', '/webhooks/stripe', content: $payload, server: array_filter([
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $signature,
    ]));
}

function checkoutPayload(): string
{
    return (string) json_encode(StripeEvents::event('checkout.session.completed', StripeEvents::checkoutSession()));
}

it('refuses an event whose signature does not verify', function (Closure $signature) {
    connectStripe();
    defaultFund();
    $payload = checkoutPayload();

    postToWebhook($payload, $signature($payload))
        ->assertStatus(400)
        ->assertExactJson(['message' => 'The webhook signature could not be verified.']);

    expect(PaymentWebhookEvent::query()->count())->toBe(0)
        ->and(Gift::query()->count())->toBe(0)
        ->and(Constituent::query()->count())->toBe(0);
})->with([
    'signed with another secret' => [fn (string $payload): string => StripeEvents::signature($payload, 'whsec_someone_else')],
    'not signed' => [fn (string $payload): ?string => null],
    'signed for a different body' => [fn (string $payload): string => StripeEvents::signature(str_replace('5000', '500000', $payload))],
    'signed ten minutes ago' => [fn (string $payload): string => StripeEvents::signature($payload, timestamp: time() - 600)],
    'a signature that is not one' => [fn (string $payload): string => 'not-a-signature'],
]);

it('refuses a signed body that is not an event', function () {
    connectStripe();
    $payload = '{"hello":"world"}';

    postToWebhook($payload, StripeEvents::signature($payload))->assertStatus(400);

    expect(PaymentWebhookEvent::query()->count())->toBe(0);
});

it('refuses every event until a signing secret is set', function () {
    connectStripe(webhookSecret: null);
    defaultFund();
    $payload = checkoutPayload();

    postToWebhook($payload, StripeEvents::signature($payload))
        ->assertStatus(503)
        ->assertExactJson(['message' => 'Webhooks are not configured yet.']);

    expect(PaymentWebhookEvent::query()->count())->toBe(0)
        ->and(Gift::query()->count())->toBe(0);
});

it('has no endpoint for a gateway it has no driver for', function () {
    connectStripe();
    $payload = checkoutPayload();

    test()->call('POST', '/webhooks/unknown', content: $payload, server: ['HTTP_STRIPE_SIGNATURE' => StripeEvents::signature($payload)])
        ->assertNotFound();

    expect(PaymentWebhookEvent::query()->count())->toBe(0);
});

it('takes a webhook without a session or a request forgery token', function () {
    $route = Route::getRoutes()->getByName('webhooks.payments');

    expect($route)->not->toBeNull()
        ->and(Route::gatherRouteMiddleware($route))
        ->not->toContain(StartSession::class)
        ->not->toContain(PreventRequestForgery::class);
});

it('keeps a record of the event with a hash of its body', function () {
    connectStripe();
    defaultFund();
    $payload = checkoutPayload();

    postToWebhook($payload, StripeEvents::signature($payload))
        ->assertOk()
        ->assertExactJson(['received' => true, 'status' => 'processed', 'duplicate' => false]);

    $event = PaymentWebhookEvent::query()->sole();

    expect($event->provider)->toBe('stripe')
        ->and($event->external_event_id)->toBe('evt_1')
        ->and($event->type)->toBe('checkout.session.completed')
        ->and($event->livemode)->toBeFalse()
        ->and($event->status)->toBe(WebhookEventStatus::Processed)
        ->and($event->payload_hash)->toBe(hash('sha256', $payload))
        ->and($event->attempts)->toBe(1)
        ->and($event->processed_at)->not->toBeNull()
        ->and($event->error)->toBeNull();
});

it('records an event once however often it is delivered', function () {
    connectStripe();
    defaultFund();

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession())->assertOk();

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession())
        ->assertOk()
        ->assertExactJson(['received' => true, 'status' => 'processed', 'duplicate' => true]);

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession())
        ->assertOk()
        ->assertJson(['duplicate' => true]);

    expect(Gift::query()->count())->toBe(1)
        ->and(Constituent::query()->count())->toBe(1)
        ->and(PaymentWebhookEvent::query()->sole()->attempts)->toBe(1);
});

it('records a payment once when a second event reports it', function () {
    connectStripe();
    defaultFund();

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession(), 'evt_1')->assertOk();

    stripeSends('checkout.session.async_payment_succeeded', StripeEvents::checkoutSession(), 'evt_2')
        ->assertOk()
        ->assertExactJson(['received' => true, 'status' => 'skipped', 'duplicate' => false]);

    $gift = Gift::query()->sole();

    expect(PaymentWebhookEvent::query()->where('external_event_id', 'evt_2')->sole()->summary)
        ->toBe("Already recorded as gift {$gift->id}.");
});

it('leaves an event it does not act on', function () {
    connectStripe();

    stripeSends('customer.created', ['id' => 'cus_1', 'object' => 'customer'])
        ->assertOk()
        ->assertExactJson(['received' => true, 'status' => 'skipped', 'duplicate' => false]);

    $event = PaymentWebhookEvent::query()->sole();

    expect($event->summary)->toBe('DonorOS does not act on this event.')
        ->and($event->processed_at)->not->toBeNull()
        ->and(Constituent::query()->count())->toBe(0);
});

it('keeps an event a rule refuses, with nothing half recorded, and does not ask for it again', function () {
    connectStripe();

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession())
        ->assertOk()
        ->assertExactJson(['received' => true, 'status' => 'failed', 'duplicate' => false]);

    $event = PaymentWebhookEvent::query()->sole();

    expect($event->status)->toBe(WebhookEventStatus::Failed)
        ->and($event->error)->toBe('Choose a default fund in Settings. A payment that names no fund is recorded to it.')
        ->and($event->processed_at)->toBeNull()
        ->and($event->attempts)->toBe(1)
        ->and(Gift::query()->count())->toBe(0)
        ->and(Constituent::query()->count())->toBe(0);
});

it('works a failed event again when it is delivered again', function () {
    connectStripe();

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession())->assertJson(['status' => 'failed']);

    defaultFund();

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession())
        ->assertOk()
        ->assertExactJson(['received' => true, 'status' => 'processed', 'duplicate' => false]);

    $event = PaymentWebhookEvent::query()->sole();

    expect($event->attempts)->toBe(2)
        ->and($event->error)->toBeNull()
        ->and(Gift::query()->count())->toBe(1);
});

it('asks for the event again when Stripe cannot be reached, and records it then', function () {
    $stripe = connectStripe()->goOffline();
    defaultFund();

    stripeSends('payment_intent.succeeded', StripeEvents::paymentIntent())
        ->assertStatus(500)
        ->assertExactJson(['message' => 'The event was received and could not be processed yet.']);

    $event = PaymentWebhookEvent::query()->sole();

    expect($event->status)->toBe(WebhookEventStatus::Failed)
        ->and($event->error)->toBe('Stripe could not be reached. Try again shortly.')
        ->and(Gift::query()->count())->toBe(0);

    $stripe->goOffline(false)
        ->respondWithList('GET /v1/checkout/sessions')
        ->respondWithList('GET /v1/invoice_payments')
        ->respond('GET /v1/charges/ch_1', StripeEvents::charge());

    stripeSends('payment_intent.succeeded', StripeEvents::paymentIntent())
        ->assertOk()
        ->assertExactJson(['received' => true, 'status' => 'processed', 'duplicate' => false]);

    expect($event->refresh()->attempts)->toBe(2)
        ->and($event->error)->toBeNull()
        ->and(Gift::query()->count())->toBe(1);
});

it('lets the database settle two events that record one payment at the same moment', function () {
    connectStripe();
    defaultFund();
    $rival = Constituent::factory()->create();
    $raced = false;

    // The moment this event's gift is written, another event writes the same payment first.
    Gift::creating(function () use ($rival, &$raced): void {
        if (! $raced) {
            $raced = true;
            recordGift($rival, 5_000, paymentMethod: PaymentMethod::Card, processor: 'stripe', processorPaymentId: 'pi_1');
        }
    });

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession())
        ->assertStatus(500)
        ->assertExactJson(['message' => 'The event was received and could not be processed yet.']);

    expect(Gift::query()->count())->toBe(0)
        ->and(Constituent::query()->count())->toBe(1)
        ->and(PaymentWebhookEvent::query()->sole()->error)
        ->toBe('Another event was recording the same payment at the same moment. This one will be delivered again.');

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession())->assertOk()->assertJson(['status' => 'processed']);

    expect(Gift::query()->where('processor_payment_id', 'pi_1')->count())->toBe(1);
});

it('reports an unexpected error, says nothing of it in the answer, and asks for the event again', function () {
    Exceptions::fake();
    connectStripe()->respondWithText('GET /v1/checkout/sessions', '<html>Bad gateway</html>');
    defaultFund();

    $response = stripeSends('payment_intent.succeeded', StripeEvents::paymentIntent())->assertStatus(500);

    expect($response->getContent())->not->toContain('Bad gateway')->not->toContain('Exception')
        ->and(PaymentWebhookEvent::query()->sole()->error)
        ->toBe('The event could not be processed because of an unexpected error. It is in the application log.')
        ->and(Gift::query()->count())->toBe(0);

    Exceptions::assertReported(UnexpectedValueException::class);
});
