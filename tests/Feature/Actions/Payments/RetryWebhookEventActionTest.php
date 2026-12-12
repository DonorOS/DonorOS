<?php

declare(strict_types=1);

use App\Actions\Payments\RetryWebhookEventAction;
use App\Enums\WebhookEventStatus;
use App\Exceptions\InvariantViolationException;
use App\Models\Gift;
use App\Models\PaymentWebhookEvent;
use Tests\Fixtures\StripeEvents;

/**
 * A Checkout payment that failed when it was delivered, because no default
 * fund was set.
 */
function failedCheckoutEvent(): PaymentWebhookEvent
{
    stripeSends('checkout.session.completed', StripeEvents::checkoutSession())->assertJson(['status' => 'failed']);

    return PaymentWebhookEvent::query()->sole();
}

it('works a failed event again from what Stripe holds', function () {
    $stripe = connectStripe();
    $event = failedCheckoutEvent();
    defaultFund('General Fund');
    $stripe->respond('GET /v1/events/evt_1', StripeEvents::event('checkout.session.completed', StripeEvents::checkoutSession()));

    $result = app(RetryWebhookEventAction::class)->handle($event);

    expect($result->event->status)->toBe(WebhookEventStatus::Processed)
        ->and($result->shouldRetry)->toBeFalse()
        ->and($event->refresh()->summary)->toBe('Recorded a $50.00 gift from Ada Lovelace to General Fund.')
        ->and($event->error)->toBeNull()
        ->and($event->attempts)->toBe(2)
        ->and($event->processed_at)->not->toBeNull()
        ->and(Gift::query()->sole()->processor_payment_id)->toBe('pi_1')
        ->and($stripe->sent())->toBe(['GET /v1/events/evt_1']);
});

it('keeps the event failed, with the new reason, when it fails again', function () {
    $stripe = connectStripe();
    $event = failedCheckoutEvent();
    $stripe->respond('GET /v1/events/evt_1', StripeEvents::event('checkout.session.completed', StripeEvents::checkoutSession()));

    $result = app(RetryWebhookEventAction::class)->handle($event);

    expect($result->event->status)->toBe(WebhookEventStatus::Failed)
        ->and($event->refresh()->error)->toBe('Choose a default fund in Settings. A payment that names no fund is recorded to it.')
        ->and($event->attempts)->toBe(2)
        ->and(Gift::query()->count())->toBe(0);
});

it('records nothing twice when the payment was recorded in the meantime', function () {
    $stripe = connectStripe();
    $event = failedCheckoutEvent();
    defaultFund();
    stripeSends('checkout.session.async_payment_succeeded', StripeEvents::checkoutSession(), 'evt_2')->assertJson(['status' => 'processed']);
    $stripe->respond('GET /v1/events/evt_1', StripeEvents::event('checkout.session.completed', StripeEvents::checkoutSession()));

    $result = app(RetryWebhookEventAction::class)->handle($event);

    expect($result->event->status)->toBe(WebhookEventStatus::Skipped)
        ->and(Gift::query()->count())->toBe(1);
});

it('refuses to retry an event that has been dealt with', function (string $state) {
    $stripe = connectStripe();
    $event = PaymentWebhookEvent::factory()->{$state}()->create(['attempts' => 1]);

    expect(fn () => app(RetryWebhookEventAction::class)->handle($event))
        ->toThrow(InvariantViolationException::class, 'This event has already been dealt with.');

    expect($stripe->sent())->toBe([])
        ->and($event->refresh()->attempts)->toBe(1);
})->with([
    'processed' => ['processed'],
    'skipped' => ['skipped'],
]);

it('says so when the event cannot be read back from Stripe', function (Closure $arrange, string $message) {
    $stripe = connectStripe();
    $event = failedCheckoutEvent();
    $arrange($stripe);

    expect(fn () => app(RetryWebhookEventAction::class)->handle($event))
        ->toThrow(InvariantViolationException::class, $message);

    expect($event->refresh()->status)->toBe(WebhookEventStatus::Failed)
        ->and($event->attempts)->toBe(1);
})->with([
    'Stripe cannot be reached' => [fn ($stripe) => $stripe->goOffline(), 'Stripe could not be reached. Try again shortly.'],
    'Stripe no longer has the event' => [
        fn ($stripe) => $stripe->respond('GET /v1/events/evt_1', ['error' => ['type' => 'invalid_request_error', 'message' => 'No such event: evt_1']], 404),
        'Stripe returned an error: No such event: evt_1',
    ],
    'the secret key was removed' => [fn () => config(['services.stripe.secret' => null]), 'Stripe is not configured yet. Set STRIPE_SECRET in the environment.'],
]);
