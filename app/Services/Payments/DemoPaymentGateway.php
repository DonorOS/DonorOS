<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Payments\Data\CheckoutRequest;
use App\Contracts\Payments\Data\CheckoutSession;
use App\Contracts\Payments\Data\ConnectionCheck;
use App\Contracts\Payments\Data\ConnectionSettings;
use App\Contracts\Payments\Data\FeeSchedule;
use App\Contracts\Payments\Data\GatewayDonor;
use App\Contracts\Payments\Data\GatewayNotification;
use App\Contracts\Payments\Data\GivingDetails;
use App\Contracts\Payments\Data\GivingLink;
use App\Contracts\Payments\Data\GivingLinkRequest;
use App\Contracts\Payments\Data\InstallmentPaid;
use App\Contracts\Payments\Data\NothingToRecord;
use App\Contracts\Payments\Data\PaymentSucceeded;
use App\Contracts\Payments\Data\WebhookEvent;
use App\Contracts\Payments\PaymentGateway;
use App\Enums\GatewayMode;
use App\Enums\PaymentMethod;
use App\Enums\RecurringFrequency;
use App\Exceptions\GatewayUnavailableException;
use App\Exceptions\InvalidWebhookException;
use App\Services\Payments\Data\DemoCheckout;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Support\Str;
use JsonException;

/**
 * The gateway a public demo hands its donors to. It takes no payment, asks
 * for no card, and reaches no other server.
 *
 * A donor who gives on a giving page is shown a page of the demo's own in
 * place of a provider's hosted checkout. Completing it makes the event a
 * provider would send, signed with the application key, and the event is
 * received and applied as any gateway's is: verified, recorded once, and
 * turned into a gift through the same actions.
 *
 * It is registered only while demo mode is on, and is then the gateway
 * the giving pages use.
 */
final class DemoPaymentGateway implements PaymentGateway
{
    public const string PROVIDER = 'demo';

    /**
     * The event made when a one-time gift is completed.
     */
    public const string PAYMENT_SUCCEEDED = 'payment.succeeded';

    /**
     * The event made when the first payment of a monthly gift is completed.
     */
    public const string INSTALLMENT_PAID = 'installment.paid';

    /**
     * How long a donor has to complete a checkout, in minutes.
     */
    private const int CHECKOUT_MINUTES = 30;

    public function __construct(
        private readonly Cache $cache,
        private readonly Config $config,
        private readonly UrlGenerator $urls,
    ) {}

    public function provider(): string
    {
        return self::PROVIDER;
    }

    public function label(): string
    {
        return 'Demo gateway';
    }

    public function mode(): GatewayMode
    {
        return GatewayMode::Test;
    }

    public function signatureHeader(): string
    {
        return 'X-DonorOS-Demo-Signature';
    }

    public function handledEvents(): array
    {
        return [self::PAYMENT_SUCCEEDED, self::INSTALLMENT_PAID];
    }

    public function canVerifyWebhooks(): bool
    {
        return $this->key() !== '';
    }

    public function verifyWebhook(string $payload, ?string $signature): WebhookEvent
    {
        if (! $this->canVerifyWebhooks()) {
            throw new GatewayUnavailableException('The demo gateway has no key to sign with.');
        }

        if ($signature === null || ! hash_equals($this->sign($payload), $signature)) {
            throw new InvalidWebhookException('The signature does not verify.');
        }

        try {
            $event = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidWebhookException('The body is not an event.');
        }

        if (! is_array($event) || ! is_string($event['id'] ?? null) || ! is_string($event['type'] ?? null) || ! is_array($event['data'] ?? null)) {
            throw new InvalidWebhookException('The body is not an event.');
        }

        return new WebhookEvent(
            provider: self::PROVIDER,
            id: $event['id'],
            type: $event['type'],
            livemode: false,
            occurredAt: CarbonImmutable::createFromTimestamp((int) ($event['created'] ?? 0)),
            object: $event['data'],
            payloadHash: hash('sha256', $payload),
        );
    }

    public function retrieveEvent(string $eventId): WebhookEvent
    {
        throw new GatewayUnavailableException('The demo gateway keeps no events to read back.');
    }

    public function interpret(WebhookEvent $event): GatewayNotification
    {
        $checkout = DemoCheckout::fromArray($event->object);

        if ($checkout === null || ! in_array($event->type, $this->handledEvents(), true)) {
            return new NothingToRecord('The demo gateway sends no other event.');
        }

        $details = GivingDetails::fromMetadata($checkout->metadata);
        $name = trim(implode(' ', array_filter([$details?->firstName, $details?->lastName])));
        $donor = new GatewayDonor(
            customerId: 'demo_cus_'.substr(hash('sha256', $checkout->donorEmail), 0, 24),
            email: $checkout->donorEmail,
            name: $name === '' ? null : $name,
        );
        $fundId = $this->id($checkout->metadata['fund_id'] ?? null);
        $campaignId = $this->id($checkout->metadata['campaign_id'] ?? null);

        if ($event->type === self::INSTALLMENT_PAID) {
            return new InstallmentPaid(
                paymentId: 'demo_in_'.$checkout->id,
                subscriptionId: 'demo_sub_'.$checkout->id,
                amountCents: $checkout->amountCents,
                currency: $checkout->currency,
                paidAt: $event->occurredAt,
                donor: $donor,
                frequency: $checkout->frequency ?? RecurringFrequency::Monthly,
                paymentMethod: PaymentMethod::Card,
                nextChargeOn: $event->occurredAt->addMonthNoOverflow(),
                fundId: $fundId,
                campaignId: $campaignId,
                references: [$checkout->id],
                details: $details,
            );
        }

        return new PaymentSucceeded(
            paymentId: 'demo_pay_'.$checkout->id,
            amountCents: $checkout->amountCents,
            currency: $checkout->currency,
            paidAt: $event->occurredAt,
            paymentMethod: PaymentMethod::Card,
            donor: $donor,
            fundId: $fundId,
            campaignId: $campaignId,
            references: [$checkout->id],
            details: $details,
        );
    }

    public function testConnection(): ConnectionCheck
    {
        return new ConnectionCheck(true, 'The demo gateway is ready. It takes no payment and asks for no card.');
    }

    public function connectionSettings(): ConnectionSettings
    {
        return new ConnectionSettings;
    }

    public function createGivingLink(GivingLinkRequest $request): GivingLink
    {
        throw new GatewayUnavailableException('The demo gateway has no hosted pages of its own. Use a giving page instead.');
    }

    public function startCheckout(CheckoutRequest $request): CheckoutSession
    {
        $checkout = DemoCheckout::fromRequest('cs_'.Str::lower(Str::random(40)), $request);

        $this->cache->put($this->cacheKey($checkout->id), $checkout->toArray(), now()->addMinutes(self::CHECKOUT_MINUTES));

        return new CheckoutSession($checkout->id, $this->urls->route('demo.checkout.show', ['session' => $checkout->id]));
    }

    public function feeSchedule(): FeeSchedule
    {
        return new FeeSchedule(290, 30);
    }

    /**
     * A checkout a donor has started and may still complete.
     */
    public function pendingCheckout(string $id): ?DemoCheckout
    {
        return DemoCheckout::fromArray($this->cache->get($this->cacheKey($id)));
    }

    /**
     * The event a provider would send for a completed checkout, with its
     * signature. A checkout's event always carries the same identifier, so
     * one that is completed twice is recorded once.
     *
     * @return array{payload: string, signature: string}
     */
    public function completionEvent(DemoCheckout $checkout): array
    {
        $payload = json_encode([
            'id' => 'evt_'.$checkout->id,
            'type' => $checkout->frequency === null ? self::PAYMENT_SUCCEEDED : self::INSTALLMENT_PAID,
            'created' => now()->getTimestamp(),
            'data' => $checkout->toArray(),
        ], JSON_THROW_ON_ERROR);

        return ['payload' => $payload, 'signature' => $this->sign($payload)];
    }

    private function sign(string $payload): string
    {
        return hash_hmac('sha256', $payload, $this->key());
    }

    private function key(): string
    {
        $key = $this->config->get('app.key');

        return is_string($key) ? $key : '';
    }

    private function cacheKey(string $id): string
    {
        return 'demo-checkout:'.$id;
    }

    private function id(?string $value): ?int
    {
        return $value !== null && preg_match('/^[0-9]{1,12}$/', $value) === 1 ? (int) $value : null;
    }
}
