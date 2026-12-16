<?php

declare(strict_types=1);

namespace Tests\Fixtures\Payments;

use App\Contracts\Payments\Data\CheckoutRequest;
use App\Contracts\Payments\Data\GivingLinkRequest;
use App\Contracts\Payments\Data\NothingToRecord;
use App\Contracts\Payments\Data\PaymentSucceeded;
use App\Contracts\Payments\PaymentGateway;
use App\Enums\GiftStatus;
use App\Enums\WebhookEventStatus;
use App\Exceptions\GatewayUnavailableException;
use App\Filament\Pages\Settings;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\PaymentWebhookEvent;
use App\Models\User;
use App\Services\Payments\PaymentGatewayManager;
use Closure;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The tests every payment gateway passes, whoever wrote its driver.
 *
 * They hold a driver to what the core relies on and cannot check for
 * itself: that a webhook is verified before it is read, that an amount is
 * an integer number of cents, that a gateway which cannot be asked says so
 * in words safe to show, and that no secret is ever shown. What the core
 * does with a notification is tested once, against a neutral gateway, in
 * `tests/Feature/Actions/Payments/NotificationHandlingTest.php`.
 *
 * A driver's tests call `describe()` from a test file of their own:
 *
 *     GatewayConformance::describe('Example Pay', fn () => new ExamplePayHarness);
 */
final class GatewayConformance
{
    /**
     * Define the suite for one gateway.
     *
     * @param  string  $name  The gateway's name, which begins each test's description.
     * @param  Closure(): GatewayHarness  $harness  Called before each test, once the application has started.
     */
    public static function describe(string $name, Closure $harness): void
    {
        describe($name, function () use ($harness): void {
            beforeEach(function () use ($harness): void {
                $this->harness = $harness();
                $this->harness->connect();
            });

            it('is registered under the name it stores gifts with, and says how it is reached', function (): void {
                $gateway = GatewayConformance::gateway($this->harness);
                $events = $gateway->handledEvents();
                $fees = $gateway->feeSchedule();

                expect($gateway->provider())->toBe($this->harness->provider())
                    ->and(trim($gateway->label()))->not->toBe('')
                    ->and($gateway->mode()->isConfigured())->toBeTrue()
                    ->and($gateway->canVerifyWebhooks())->toBeTrue()
                    ->and($gateway->signatureHeader())->toMatch('/^[A-Za-z][A-Za-z0-9-]*$/')
                    ->and($events)->not->toBeEmpty()
                    ->and($events)->toBe(array_values(array_unique($events)))
                    ->and($events)->each->toBeString()->not->toBe('')
                    ->and(app(PaymentGatewayManager::class)->webhookUrl($gateway))->toEndWith('/webhooks/'.$this->harness->provider())
                    ->and($fees->basisPoints)->toBeBetween(0, 10_000)
                    ->and($fees->fixedCents)->toBeGreaterThanOrEqual(0);
            });

            it('refuses a webhook that its provider did not sign, and records nothing', function (): void {
                $payment = $this->harness->payment(5_000);
                $changed = $this->harness->payment(500_000);

                GatewayConformance::deliver($this->harness, $payment->signedAs('forged'))->assertStatus(400);
                GatewayConformance::deliver($this->harness, $payment->signedAs(null))->assertStatus(400);
                GatewayConformance::deliver($this->harness, $changed->signedAs($payment->signature))->assertStatus(400);

                $this->assertDatabaseCount('payment_webhook_events', 0);
                $this->assertDatabaseCount('gifts', 0);
            });

            it('refuses a forged webhook before it reads the body', function (): void {
                $forged = new GatewayDelivery('This is not an event.', 'forged', 'none', 'none');

                GatewayConformance::deliver($this->harness, $forged)->assertStatus(400);

                $this->assertDatabaseCount('payment_webhook_events', 0);
            });

            it('verifies no webhook until its signing secret is set', function (): void {
                $payment = $this->harness->payment(5_000);
                $this->harness->connectWithoutSigningSecret();

                expect(GatewayConformance::gateway($this->harness)->canVerifyWebhooks())->toBeFalse();

                GatewayConformance::deliver($this->harness, $payment)->assertStatus(503);

                $this->assertDatabaseCount('payment_webhook_events', 0);
                $this->assertDatabaseCount('gifts', 0);
            });

            it('reads an event under its own name, with the hash of the body as it was sent', function (): void {
                $payment = $this->harness->payment(5_000);

                $event = GatewayConformance::gateway($this->harness)->verifyWebhook($payment->payload, $payment->signature);

                expect($event->provider)->toBe($this->harness->provider())
                    ->and($event->id)->toBe($payment->eventId)
                    ->and($event->type)->toBe($payment->type)
                    ->and($event->payloadHash)->toBe(hash('sha256', $payment->payload));
            });

            it('reports a payment as an integer number of cents', function (int $amountCents): void {
                $payment = $this->harness->payment($amountCents);
                $gateway = GatewayConformance::gateway($this->harness);

                $notification = $gateway->interpret($gateway->verifyWebhook($payment->payload, $payment->signature));

                expect($notification)->toBeInstanceOf(PaymentSucceeded::class)
                    ->and($notification->amountCents)->toBe($amountCents)
                    ->and($notification->currency)->toBe('USD')
                    ->and($notification->paymentId)->toBe($payment->paymentId);
            })->with([
                'one cent' => 1,
                '$0.29' => 29,
                '$19.99' => 1_999,
                '$1,000.01' => 100_001,
                '$1,234,567.89' => 123_456_789,
            ]);

            it('has a payment recorded once, however often its event is delivered', function (): void {
                defaultFund();
                $payment = $this->harness->payment(5_000);

                GatewayConformance::deliver($this->harness, $payment)
                    ->assertOk()
                    ->assertJson(['received' => true, 'status' => 'processed', 'duplicate' => false]);
                GatewayConformance::deliver($this->harness, $payment)
                    ->assertOk()
                    ->assertJson(['received' => true, 'duplicate' => true]);

                $gift = Gift::query()->sole();
                $event = PaymentWebhookEvent::query()->sole();

                expect($gift->only(['amount_cents', 'currency', 'processor', 'processor_payment_id', 'status']))->toBe([
                    'amount_cents' => 5_000,
                    'currency' => 'USD',
                    'processor' => $this->harness->provider(),
                    'processor_payment_id' => $payment->paymentId,
                    'status' => GiftStatus::Posted,
                ])
                    ->and($event->only(['provider', 'external_event_id', 'type', 'payload_hash', 'status']))->toBe([
                        'provider' => $this->harness->provider(),
                        'external_event_id' => $payment->eventId,
                        'type' => $payment->type,
                        'payload_hash' => hash('sha256', $payment->payload),
                        'status' => WebhookEventStatus::Processed,
                    ]);
            });

            it('has nothing to record for an event it does not act on', function (): void {
                defaultFund();
                $delivery = $this->harness->eventOfNoInterest();
                $gateway = GatewayConformance::gateway($this->harness);

                expect($gateway->interpret($gateway->verifyWebhook($delivery->payload, $delivery->signature)))
                    ->toBeInstanceOf(NothingToRecord::class);

                GatewayConformance::deliver($this->harness, $delivery)
                    ->assertOk()
                    ->assertJson(['received' => true, 'status' => 'skipped']);

                $this->assertDatabaseCount('gifts', 0);
            });

            it('reads an event back by its identifier, or says that it cannot', function (): void {
                defaultFund();
                $payment = $this->harness->payment(5_000);
                GatewayConformance::deliver($this->harness, $payment)->assertOk();
                $this->harness->expectEventReadBack($payment);
                $gateway = GatewayConformance::gateway($this->harness);

                try {
                    $event = $gateway->retrieveEvent($payment->eventId);
                } catch (GatewayUnavailableException $exception) {
                    GatewayConformance::expectSafeToShow($this->harness, $exception->getMessage());

                    return;
                }

                $notification = $gateway->interpret($event);

                expect($event->provider)->toBe($this->harness->provider())
                    ->and($event->id)->toBe($payment->eventId)
                    ->and($event->type)->toBe($payment->type)
                    ->and($notification)->toBeInstanceOf(PaymentSucceeded::class)
                    ->and($notification->paymentId)->toBe($payment->paymentId)
                    ->and($notification->amountCents)->toBe(5_000);
            });

            it('answers a test of its connection whatever its provider does', function (): void {
                $connected = GatewayConformance::gateway($this->harness)->testConnection();

                expect($connected->ok)->toBeTrue();
                GatewayConformance::expectSafeToShow($this->harness, $connected->message);

                foreach ($this->harness->outages() as $outage => $arrange) {
                    $arrange();
                    $check = GatewayConformance::gateway($this->harness)->testConnection();

                    expect($check->ok)->toBeFalse("The connection test passed while {$outage}.");
                    GatewayConformance::expectSafeToShow($this->harness, $check->message);
                }

                $this->harness->connectWithoutSigningSecret();

                GatewayConformance::expectSafeToShow($this->harness, GatewayConformance::gateway($this->harness)->testConnection()->message);
            });

            it('starts a checkout at an address a donor can be sent to', function (): void {
                $request = new CheckoutRequest(
                    amountCents: 2_500,
                    currency: 'USD',
                    description: 'A gift to the General Fund',
                    donorEmail: 'ada@example.org',
                    successUrl: url('/give/thanks'),
                    cancelUrl: url('/give'),
                    fund: Fund::factory()->create(['name' => 'General Fund']),
                );
                $this->harness->expectCheckout();

                $session = GatewayConformance::gateway($this->harness)->startCheckout($request);

                expect($session->id)->not->toBe('')
                    ->and(parse_url($session->url, PHP_URL_SCHEME))->toBeIn(['https', 'http'])
                    ->and(parse_url($session->url, PHP_URL_HOST))->toBeString();

                foreach ($this->harness->outages() as $outage => $arrange) {
                    $arrange();

                    try {
                        GatewayConformance::gateway($this->harness)->startCheckout($request);
                    } catch (GatewayUnavailableException $exception) {
                        GatewayConformance::expectSafeToShow($this->harness, $exception->getMessage());

                        continue;
                    }

                    $this->fail("A checkout was started while {$outage}.");
                }
            });

            it('makes a giving link, or says that it cannot', function (): void {
                $request = new GivingLinkRequest(2_500, 'USD', Fund::factory()->create(['name' => 'General Fund']));
                $this->harness->expectGivingLink();

                try {
                    $link = GatewayConformance::gateway($this->harness)->createGivingLink($request);
                } catch (GatewayUnavailableException $exception) {
                    GatewayConformance::expectSafeToShow($this->harness, $exception->getMessage());

                    return;
                }

                expect($link->id)->not->toBe('')
                    ->and(parse_url($link->url, PHP_URL_SCHEME))->toBeIn(['https', 'http'])
                    ->and(parse_url($link->url, PHP_URL_HOST))->toBeString();
            });

            it('names its settings, and Settings shows the value of none', function (): void {
                $gateway = GatewayConformance::gateway($this->harness);
                $settings = $gateway->connectionSettings();
                config(['donoros.payments.gateway' => $this->harness->provider()]);

                expect($settings->variables)->each->toMatch('/^[A-Z][A-Z0-9_]*$/')
                    ->and($settings->webhookSecret === null || in_array($settings->webhookSecret, $settings->variables, true))->toBeTrue()
                    ->and($this->harness->secrets())->not->toBeEmpty();

                $page = Livewire::actingAs(User::factory()->create())->test(Settings::class)->assertSee($gateway->label());

                foreach ($this->harness->secrets() as $secret) {
                    $page->assertDontSeeHtml($secret);
                }
            });
        });
    }

    /**
     * The driver as the application finds it.
     */
    public static function gateway(GatewayHarness $harness): PaymentGateway
    {
        return app(PaymentGatewayManager::class)->find($harness->provider())
            ?? throw new LogicException("No gateway is registered as [{$harness->provider()}]. Register the driver before the suite runs.");
    }

    /**
     * Post a delivery to the gateway's webhook address, as its provider does.
     *
     * @return TestResponse<Response>
     */
    public static function deliver(GatewayHarness $harness, GatewayDelivery $delivery): TestResponse
    {
        $header = 'HTTP_'.strtoupper(str_replace('-', '_', self::gateway($harness)->signatureHeader()));

        return test()->call('POST', '/webhooks/'.$harness->provider(), content: $delivery->payload, server: [
            'CONTENT_TYPE' => 'application/json',
            ...($delivery->signature === null ? [] : [$header => $delivery->signature]),
        ]);
    }

    /**
     * Words a person will read: they say something, and hold no secret.
     */
    public static function expectSafeToShow(GatewayHarness $harness, string $message): void
    {
        expect(trim($message))->not->toBe('');

        foreach ($harness->secrets() as $secret) {
            expect($message)->not->toContain($secret);
        }
    }
}
