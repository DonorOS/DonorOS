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
use App\Contracts\Payments\Data\InstallmentFailed;
use App\Contracts\Payments\Data\InstallmentPaid;
use App\Contracts\Payments\Data\NothingToRecord;
use App\Contracts\Payments\Data\PaymentReturned;
use App\Contracts\Payments\Data\PaymentSucceeded;
use App\Contracts\Payments\Data\SubscriptionChanged;
use App\Contracts\Payments\Data\WebhookEvent;
use App\Contracts\Payments\PaymentGateway;
use App\Enums\GatewayMode;
use App\Enums\PaymentMethod;
use App\Enums\RecurringFrequency;
use App\Enums\RecurringPlanStatus;
use App\Enums\ReversalReason;
use App\Exceptions\GatewayUnavailableException;
use App\Exceptions\InvalidWebhookException;
use Carbon\CarbonImmutable;

/**
 * A payment gateway that is not part of the core: "Northwind Pay", stored
 * as `northwind`. It stands for a driver that an extension registers.
 *
 * Its webhooks are signed with HMAC-SHA256 of the body under `SECRET`, in
 * the `X-Northwind-Signature` header. `NorthwindEvents` builds what it
 * sends, and it reports every kind of notification the contract has.
 *
 * It keeps each event it has sent, as a provider does, so that one can be
 * read back. While it is offline nothing can be asked of it.
 */
final class FakeGateway implements PaymentGateway
{
    public const string PROVIDER = 'northwind';

    public const string SECRET = 'northwind-signing-secret';

    public const string PAYMENT_COMPLETED = 'payment.completed';

    public const string INSTALLMENT_PAID = 'installment.paid';

    public const string INSTALLMENT_FAILED = 'installment.failed';

    public const string SUBSCRIPTION_CHANGED = 'subscription.changed';

    public const string PAYMENT_RETURNED = 'payment.returned';

    private const string UNREACHABLE = 'Northwind Pay could not be reached. Try again shortly.';

    /**
     * The checkouts it was asked to open.
     *
     * @var list<CheckoutRequest>
     */
    public array $checkouts = [];

    /**
     * The body of each event it has sent, by the event's identifier.
     *
     * @var array<string, string>
     */
    private array $sent = [];

    private bool $isOffline = false;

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

    /**
     * Answer nothing, as a provider that cannot be reached.
     */
    public function goOffline(bool $isOffline = true): self
    {
        $this->isOffline = $isOffline;

        return $this;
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
        return [
            self::PAYMENT_COMPLETED,
            self::INSTALLMENT_PAID,
            self::INSTALLMENT_FAILED,
            self::SUBSCRIPTION_CHANGED,
            self::PAYMENT_RETURNED,
        ];
    }

    public function canVerifyWebhooks(): bool
    {
        return $this->hasSigningSecret;
    }

    public function verifyWebhook(string $payload, ?string $signature): WebhookEvent
    {
        if (! $this->hasSigningSecret) {
            throw new GatewayUnavailableException('The Northwind Pay signing secret is not set.');
        }

        if ($signature === null || ! hash_equals(self::sign($payload), $signature)) {
            throw new InvalidWebhookException('The signature does not match.');
        }

        $event = $this->read($payload);
        $this->sent[$event->id] = $payload;

        return $event;
    }

    public function retrieveEvent(string $eventId): WebhookEvent
    {
        if ($this->isOffline) {
            throw new GatewayUnavailableException(self::UNREACHABLE);
        }

        if (! isset($this->sent[$eventId])) {
            throw new GatewayUnavailableException('Northwind Pay has no event with this identifier.');
        }

        return $this->read($this->sent[$eventId]);
    }

    public function interpret(WebhookEvent $event): GatewayNotification
    {
        if ($this->isOffline) {
            throw new GatewayUnavailableException(self::UNREACHABLE);
        }

        $data = $event->object;

        return match ($event->type) {
            self::PAYMENT_COMPLETED => new PaymentSucceeded(
                paymentId: (string) $data['payment_id'],
                amountCents: (int) $data['amount_cents'],
                currency: (string) $data['currency'],
                paidAt: $event->occurredAt,
                paymentMethod: PaymentMethod::from((string) ($data['method'] ?? 'card')),
                donor: $this->donor($data),
                fundId: $this->id($data['fund_id'] ?? null),
                campaignId: $this->id($data['campaign_id'] ?? null),
            ),
            self::INSTALLMENT_PAID => new InstallmentPaid(
                paymentId: (string) $data['payment_id'],
                subscriptionId: (string) $data['subscription_id'],
                amountCents: (int) $data['amount_cents'],
                currency: (string) $data['currency'],
                paidAt: $event->occurredAt,
                donor: $this->donor($data),
                frequency: RecurringFrequency::from((string) $data['frequency']),
                paymentMethod: PaymentMethod::tryFrom((string) ($data['method'] ?? '')),
                nextChargeOn: $this->date($data['next_charge_on'] ?? null),
                fundId: $this->id($data['fund_id'] ?? null),
                campaignId: $this->id($data['campaign_id'] ?? null),
                paymentMethodExpiresOn: $this->month($data['card_expires'] ?? null),
            ),
            self::INSTALLMENT_FAILED => new InstallmentFailed(
                paymentId: (string) $data['payment_id'],
                subscriptionId: (string) $data['subscription_id'],
                attemptCount: (int) $data['attempt'],
                failedAt: $event->occurredAt,
                nextAttemptAt: $this->date($data['next_attempt_at'] ?? null),
                reason: is_string($data['reason'] ?? null) ? $data['reason'] : null,
            ),
            self::SUBSCRIPTION_CHANGED => new SubscriptionChanged(
                subscriptionId: (string) $data['subscription_id'],
                status: RecurringPlanStatus::tryFrom((string) ($data['status'] ?? '')),
                amountCents: $this->id($data['amount_cents'] ?? null),
                frequency: RecurringFrequency::tryFrom((string) ($data['frequency'] ?? '')),
                nextChargeOn: $this->date($data['next_charge_on'] ?? null),
                canceledAt: $this->date($data['canceled_at'] ?? null),
                paymentMethodExpiresOn: $this->month($data['card_expires'] ?? null),
            ),
            self::PAYMENT_RETURNED => new PaymentReturned(
                paymentIds: [(string) $data['payment_id']],
                amountCents: (int) $data['amount_cents'],
                isRunningTotal: (bool) $data['is_running_total'],
                currency: (string) $data['currency'],
                returnedAt: $event->occurredAt,
                reason: ReversalReason::from((string) $data['reason']),
                reference: (string) $data['return_id'],
            ),
            default => new NothingToRecord('Northwind Pay events of this kind are not recorded.'),
        };
    }

    public function testConnection(): ConnectionCheck
    {
        return $this->isOffline
            ? new ConnectionCheck(false, self::UNREACHABLE)
            : new ConnectionCheck(true, 'Connected to Northwind Pay.');
    }

    public function connectionSettings(): ConnectionSettings
    {
        return new ConnectionSettings;
    }

    public function createGivingLink(GivingLinkRequest $request): GivingLink
    {
        if ($this->isOffline) {
            throw new GatewayUnavailableException(self::UNREACHABLE);
        }

        return new GivingLink('nwl_1', 'https://pay.northwind.test/l/nwl_1');
    }

    public function startCheckout(CheckoutRequest $request): CheckoutSession
    {
        if ($this->isOffline) {
            throw new GatewayUnavailableException(self::UNREACHABLE);
        }

        $this->checkouts[] = $request;

        return new CheckoutSession('nwc_1', 'https://pay.northwind.test/c/nwc_1');
    }

    public function feeSchedule(): FeeSchedule
    {
        return new FeeSchedule(250, 25);
    }

    /**
     * An event as `NorthwindEvents::event()` wrote it.
     */
    private function read(string $payload): WebhookEvent
    {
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

    /**
     * @param  array<string, mixed>  $data
     */
    private function donor(array $data): GatewayDonor
    {
        return new GatewayDonor(
            customerId: (string) $data['customer_id'],
            email: (string) $data['email'],
            name: (string) $data['name'],
        );
    }

    private function id(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        return is_string($value) ? CarbonImmutable::parse($value) : null;
    }

    /**
     * A card's expiry as Northwind Pay writes it, such as `2027-03`: the
     * first day of that month. The core keeps the last.
     */
    private function month(mixed $value): ?CarbonImmutable
    {
        return is_string($value) ? CarbonImmutable::parse($value.'-01') : null;
    }
}
