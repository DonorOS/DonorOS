<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Contracts\Payments\Data\CheckoutRequest;
use App\Contracts\Payments\Data\CheckoutSession;
use App\Contracts\Payments\Data\ConnectionCheck;
use App\Contracts\Payments\Data\ConnectionSettings;
use App\Contracts\Payments\Data\FeeSchedule;
use App\Contracts\Payments\Data\GatewayDonor;
use App\Contracts\Payments\Data\GatewayNotification;
use App\Contracts\Payments\Data\GivingLink;
use App\Contracts\Payments\Data\GivingLinkRequest;
use App\Contracts\Payments\Data\NothingToRecord;
use App\Contracts\Payments\Data\PaymentSucceeded;
use App\Contracts\Payments\Data\WebhookEvent;
use App\Contracts\Payments\PaymentGateway;
use App\Enums\GatewayMode;
use App\Enums\PaymentMethod;
use App\Exceptions\GatewayUnavailableException;
use App\Exceptions\InvalidWebhookException;
use Carbon\CarbonImmutable;

/**
 * A payment gateway that is not part of the core: "Northwind Pay", stored
 * as `northwind`. It stands for a driver that an extension registers.
 *
 * Its webhooks are signed with HMAC-SHA256 of the body under `SECRET`, in
 * the `X-Northwind-Signature` header.
 */
final class FakeGateway implements PaymentGateway
{
    public const string PROVIDER = 'northwind';

    public const string SECRET = 'northwind-signing-secret';

    /**
     * The checkouts it was asked to open.
     *
     * @var list<CheckoutRequest>
     */
    public array $checkouts = [];

    public function __construct(
        private readonly string $provider = self::PROVIDER,
        private readonly GatewayMode $mode = GatewayMode::Test,
        private readonly bool $hasSigningSecret = true,
    ) {}

    /**
     * The signature this gateway puts on a webhook body.
     */
    public static function sign(string $payload): string
    {
        return hash_hmac('sha256', $payload, self::SECRET);
    }

    public function provider(): string
    {
        return $this->provider;
    }

    public function label(): string
    {
        return 'Northwind Pay';
    }

    public function mode(): GatewayMode
    {
        return $this->mode;
    }

    public function signatureHeader(): string
    {
        return 'X-Northwind-Signature';
    }

    public function handledEvents(): array
    {
        return ['payment.completed'];
    }

    public function canVerifyWebhooks(): bool
    {
        return $this->hasSigningSecret;
    }

    public function verifyWebhook(string $payload, ?string $signature): WebhookEvent
    {
        if ($signature === null || ! hash_equals(self::sign($payload), $signature)) {
            throw new InvalidWebhookException('The signature does not match.');
        }

        /** @var array{id: string, type: string, created: string, data: array<string, mixed>} $event */
        $event = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);

        return new WebhookEvent(
            provider: $this->provider,
            id: $event['id'],
            type: $event['type'],
            livemode: false,
            occurredAt: CarbonImmutable::parse($event['created']),
            object: $event['data'],
            payloadHash: hash('sha256', $payload),
        );
    }

    public function retrieveEvent(string $eventId): WebhookEvent
    {
        throw new GatewayUnavailableException('Northwind Pay keeps no events to read back.');
    }

    public function interpret(WebhookEvent $event): GatewayNotification
    {
        if ($event->type !== 'payment.completed') {
            return new NothingToRecord('Northwind Pay events of this kind are not recorded.');
        }

        return new PaymentSucceeded(
            paymentId: (string) $event->object['payment_id'],
            amountCents: (int) $event->object['amount_cents'],
            currency: (string) $event->object['currency'],
            paidAt: $event->occurredAt,
            paymentMethod: PaymentMethod::Card,
            donor: new GatewayDonor(
                customerId: (string) $event->object['customer_id'],
                email: (string) $event->object['email'],
                name: (string) $event->object['name'],
            ),
        );
    }

    public function testConnection(): ConnectionCheck
    {
        return new ConnectionCheck(true, 'Connected to Northwind Pay.');
    }

    public function connectionSettings(): ConnectionSettings
    {
        return new ConnectionSettings;
    }

    public function createGivingLink(GivingLinkRequest $request): GivingLink
    {
        return new GivingLink('nwl_1', 'https://pay.northwind.test/l/nwl_1');
    }

    public function startCheckout(CheckoutRequest $request): CheckoutSession
    {
        $this->checkouts[] = $request;

        return new CheckoutSession('nwc_1', 'https://pay.northwind.test/c/nwc_1');
    }

    public function feeSchedule(): FeeSchedule
    {
        return new FeeSchedule(250, 25);
    }
}
