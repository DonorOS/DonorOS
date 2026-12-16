<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet;

use App\Contracts\Payments\Data\CheckoutRequest;
use App\Contracts\Payments\Data\CheckoutSession;
use App\Contracts\Payments\Data\ConnectionCheck;
use App\Contracts\Payments\Data\ConnectionSettings;
use App\Contracts\Payments\Data\FeeSchedule;
use App\Contracts\Payments\Data\GatewayNotification;
use App\Contracts\Payments\Data\GivingLink;
use App\Contracts\Payments\Data\GivingLinkRequest;
use App\Contracts\Payments\Data\WebhookEvent;
use App\Contracts\Payments\PaymentGateway;
use App\Enums\GatewayMode;
use App\Exceptions\GatewayUnavailableException;
use App\Exceptions\InvalidWebhookException;
use App\Services\Organization\OrganizationSettingsService;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use DonorOS\AuthorizeNet\Actions\OpenCheckoutAction;
use DonorOS\AuthorizeNet\Data\Credentials;
use DonorOS\AuthorizeNet\Enums\Environment;
use DonorOS\AuthorizeNet\Services\Amounts;
use DonorOS\AuthorizeNet\Services\ApiClient;
use DonorOS\AuthorizeNet\Services\EventInterpreter;
use DonorOS\AuthorizeNet\Services\SignatureVerifier;
use Illuminate\Support\Str;

/**
 * Authorize.net, as DonorOS reaches it: a gift by card on the payment page
 * Authorize.net hosts (Accept Hosted), reported back by webhook.
 *
 * It takes cards only. Authorize.net sends no notification when a bank
 * payment is returned, so a gift paid from a bank account could stand in
 * the ledger after the money had gone back.
 */
final class AuthorizeNetGateway implements PaymentGateway
{
    public const string PROVIDER = 'authorize_net';

    /**
     * How long a donor has to open Authorize.net's payment page, in
     * minutes. Authorize.net honors a form token for fifteen.
     */
    private const int TOKEN_MINUTES = 14;

    public function __construct(
        private readonly Credentials $credentials,
        private readonly ApiClient $api,
        private readonly SignatureVerifier $signatures,
        private readonly EventInterpreter $interpreter,
        private readonly OpenCheckoutAction $open,
        private readonly Amounts $amounts,
        private readonly OrganizationSettingsService $settings,
        private readonly int $feeBasisPoints = 290,
        private readonly int $feeFixedCents = 30,
    ) {}

    public function provider(): string
    {
        return self::PROVIDER;
    }

    public function label(): string
    {
        return 'Authorize.net';
    }

    public function mode(): GatewayMode
    {
        return match (true) {
            ! $this->credentials->canCallApi() => GatewayMode::NotConfigured,
            $this->credentials->environment === Environment::Sandbox => GatewayMode::Test,
            default => GatewayMode::Live,
        };
    }

    public function signatureHeader(): string
    {
        return SignatureVerifier::HEADER;
    }

    public function handledEvents(): array
    {
        return [
            EventInterpreter::PAID,
            EventInterpreter::RELEASED,
            EventInterpreter::REFUNDED,
            EventInterpreter::VOIDED,
        ];
    }

    public function canVerifyWebhooks(): bool
    {
        return $this->credentials->canVerifyWebhooks();
    }

    public function verifyWebhook(string $payload, ?string $signature): WebhookEvent
    {
        if (! $this->credentials->canVerifyWebhooks()) {
            throw new GatewayUnavailableException('The Authorize.net Signature Key is not set. Set AUTHORIZE_NET_SIGNATURE_KEY in the environment.');
        }

        if (! $this->signatures->isValid($payload, $signature, $this->credentials->signatureKey)) {
            throw new InvalidWebhookException('The signature does not match the Authorize.net Signature Key.');
        }

        $notification = json_decode($payload, true);

        return $this->event(is_array($notification) ? $notification : [], hash('sha256', $payload))
            ?? throw new InvalidWebhookException('The body is not an Authorize.net notification.');
    }

    /**
     * Authorize.net gives back a notification it has delivered without
     * what it was about. An event's identifier therefore carries both: the
     * notification's identifier and, after a colon, the identifier of what
     * it is about. The kind of event and its time are read back.
     */
    public function retrieveEvent(string $eventId): WebhookEvent
    {
        [$notificationId, $entityId] = array_pad(explode(':', $eventId, 2), 2, null);

        if (preg_match('/^[A-Za-z0-9-]{1,64}$/', (string) $notificationId) !== 1) {
            throw new GatewayUnavailableException('This event did not come from Authorize.net, so it cannot be read back.');
        }

        $notification = $this->api->notification((string) $notificationId);

        $event = $this->event(
            [...$notification, 'notificationId' => $notificationId, 'payload' => ['id' => $entityId]],
            hash('sha256', (string) json_encode($notification)),
        );

        return $event !== null && $event->id === $eventId
            ? $event
            : throw new GatewayUnavailableException('Authorize.net gave back a different notification from the one asked for.');
    }

    public function interpret(WebhookEvent $event): GatewayNotification
    {
        return $this->interpreter->interpret($event);
    }

    public function testConnection(): ConnectionCheck
    {
        try {
            $this->api->ask('getMerchantDetailsRequest');
        } catch (GatewayUnavailableException $exception) {
            return new ConnectionCheck(false, $exception->getMessage());
        }

        $account = $this->mode() === GatewayMode::Test ? 'a sandbox account' : 'a production account';

        return new ConnectionCheck(true, $this->canVerifyWebhooks()
            ? "Connected to Authorize.net, to {$account}."
            : "Connected to Authorize.net, to {$account}, but webhooks cannot be verified until AUTHORIZE_NET_SIGNATURE_KEY is set.");
    }

    public function connectionSettings(): ConnectionSettings
    {
        return new ConnectionSettings(
            ['AUTHORIZE_NET_LOGIN_ID', 'AUTHORIZE_NET_TRANSACTION_KEY', 'AUTHORIZE_NET_SIGNATURE_KEY', 'AUTHORIZE_NET_ENVIRONMENT'],
            'AUTHORIZE_NET_SIGNATURE_KEY',
        );
    }

    /**
     * Authorize.net hosts no page of its own that a link could open: its
     * payment page is opened for one payment at a time.
     */
    public function createGivingLink(GivingLinkRequest $request): GivingLink
    {
        throw new GatewayUnavailableException('Authorize.net has no giving links. Share a giving page instead.');
    }

    /**
     * Ask Authorize.net for a form token, keep the checkout, and send the
     * donor to the page that opens Authorize.net's with it.
     */
    public function startCheckout(CheckoutRequest $request): CheckoutSession
    {
        if ($request->frequency !== null) {
            throw new GatewayUnavailableException('Recurring gifts cannot be taken through Authorize.net yet.');
        }

        $reference = Str::lower(Str::random(20));
        $details = $request->details;

        $reply = $this->api->ask('getHostedPaymentPageRequest', [
            'transactionRequest' => [
                'transactionType' => 'authCaptureTransaction',
                'amount' => $this->amounts->toDecimal($request->amountCents),
                'currencyCode' => mb_strtoupper($request->currency),
                'order' => [
                    'invoiceNumber' => $reference,
                    'description' => mb_substr($request->description, 0, 255),
                ],
                'customer' => ['email' => mb_substr($request->donorEmail, 0, 255)],
                'billTo' => [
                    'firstName' => $this->cut($details->firstName, 50),
                    'lastName' => $this->cut($details->lastName, 50),
                    'address' => $this->cut(trim("{$details->addressLine1} {$details->addressLine2}"), 60),
                    'city' => $this->cut($details->addressCity, 40),
                    'state' => $this->cut($details->addressRegion, 40),
                    'zip' => $this->cut($details->addressPostalCode, 20),
                    'country' => $this->cut($details->addressCountry, 60),
                ],
            ],
            'hostedPaymentSettings' => ['setting' => [
                $this->setting('hostedPaymentReturnOptions', [
                    'showReceipt' => true,
                    'url' => $request->successUrl,
                    'urlText' => 'Continue',
                    'cancelUrl' => $request->cancelUrl,
                    'cancelUrlText' => 'Cancel',
                ]),
                $this->setting('hostedPaymentButtonOptions', ['text' => 'Give']),
                // Cards only: the bank account fields stay off even where
                // the account could take them.
                $this->setting('hostedPaymentPaymentOptions', [
                    'cardCodeRequired' => true,
                    'showCreditCard' => true,
                    'showBankAccount' => false,
                ]),
                $this->setting('hostedPaymentBillingAddressOptions', ['show' => true, 'required' => false]),
                $this->setting('hostedPaymentCustomerOptions', ['showEmail' => false, 'requiredEmail' => false, 'addPaymentProfile' => false]),
                $this->setting('hostedPaymentOrderOptions', ['show' => true, 'merchantName' => $this->settings->current()->name]),
            ]],
        ]);

        $token = $reply->text('token')
            ?? throw new GatewayUnavailableException('Authorize.net did not return a payment page. Try again shortly.');

        $checkout = $this->open->handle($request, $reference, $token, CarbonImmutable::now()->addMinutes(self::TOKEN_MINUTES));

        return new CheckoutSession($checkout->reference, route('authorize-net.checkout', ['reference' => $checkout->reference]));
    }

    public function feeSchedule(): FeeSchedule
    {
        return new FeeSchedule(min(10_000, max(0, $this->feeBasisPoints)), max(0, $this->feeFixedCents));
    }

    /**
     * The event in a notification. Null when it is not one.
     *
     * @param  array<array-key, mixed>  $notification
     */
    private function event(array $notification, string $payloadHash): ?WebhookEvent
    {
        $id = $notification['notificationId'] ?? null;
        $type = $notification['eventType'] ?? null;

        if (! is_string($id) || preg_match('/^[A-Za-z0-9-]{1,64}$/', $id) !== 1) {
            return null;
        }

        if (! is_string($type) || preg_match('/^[A-Za-z][A-Za-z0-9.]{0,99}$/', $type) !== 1) {
            return null;
        }

        $payload = $notification['payload'] ?? null;
        $entityId = is_array($payload) ? ($payload['id'] ?? null) : null;
        $entityId = is_int($entityId) ? (string) $entityId : $entityId;
        $entityId = is_string($entityId) && preg_match('/^[0-9]{1,20}$/', $entityId) === 1 ? $entityId : null;

        return new WebhookEvent(
            provider: self::PROVIDER,
            id: $entityId === null ? $id : "{$id}:{$entityId}",
            type: $type,
            livemode: $this->credentials->environment === Environment::Production,
            occurredAt: $this->time($notification['eventDate'] ?? null),
            object: $entityId === null ? [] : ['id' => $entityId],
            payloadHash: $payloadHash,
        );
    }

    /**
     * When a notification says its event happened, which Authorize.net
     * gives in UTC.
     */
    private function time(mixed $eventDate): CarbonImmutable
    {
        $timezone = (string) config('app.timezone');

        if (! is_string($eventDate) || $eventDate === '') {
            return CarbonImmutable::now($timezone);
        }

        try {
            return CarbonImmutable::parse($eventDate, 'UTC')->setTimezone($timezone);
        } catch (InvalidFormatException) {
            return CarbonImmutable::now($timezone);
        }
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array{settingName: string, settingValue: string}
     */
    private function setting(string $name, array $value): array
    {
        return ['settingName' => $name, 'settingValue' => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
    }

    private function cut(?string $text, int $length): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : mb_substr($text, 0, $length);
    }
}
