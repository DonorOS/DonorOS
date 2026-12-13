<?php

declare(strict_types=1);

namespace App\Contracts\Payments;

use App\Contracts\Payments\Data\CheckoutRequest;
use App\Contracts\Payments\Data\CheckoutSession;
use App\Contracts\Payments\Data\ConnectionCheck;
use App\Contracts\Payments\Data\ConnectionSettings;
use App\Contracts\Payments\Data\FeeSchedule;
use App\Contracts\Payments\Data\GatewayNotification;
use App\Contracts\Payments\Data\GivingLink;
use App\Contracts\Payments\Data\GivingLinkRequest;
use App\Contracts\Payments\Data\WebhookEvent;
use App\Enums\GatewayMode;
use App\Exceptions\GatewayUnavailableException;
use App\Exceptions\InvalidWebhookException;

/**
 * A payment gateway, as the rest of DonorOS sees one.
 *
 * The gateway captures payments. DonorOS never sees a card or bank account
 * number: it receives the gateway's events, verifies them, and records what
 * they mean. A driver turns its own events into the notifications in
 * `App\Contracts\Payments\Data`, which the actions in `App\Actions\Payments`
 * apply to the ledger without knowing which gateway sent them.
 */
interface PaymentGateway
{
    /**
     * The name gifts, plans, and events from this gateway are stored under.
     */
    public function provider(): string;

    /**
     * The name shown to people.
     */
    public function label(): string;

    public function mode(): GatewayMode;

    /**
     * The request header that carries the signature of a webhook.
     */
    public function signatureHeader(): string;

    /**
     * The events the gateway should be set to send, by its own names.
     *
     * @return list<string>
     */
    public function handledEvents(): array;

    /**
     * Whether a signing secret is set, so that webhooks can be verified.
     */
    public function canVerifyWebhooks(): bool;

    /**
     * Verify a delivered webhook and read its event. Nothing in the body is
     * trusted before the signature verifies.
     *
     * @throws InvalidWebhookException
     * @throws GatewayUnavailableException When no signing secret is set.
     */
    public function verifyWebhook(string $payload, ?string $signature): WebhookEvent;

    /**
     * Read an event back from the gateway, to work it again.
     *
     * @throws GatewayUnavailableException
     */
    public function retrieveEvent(string $eventId): WebhookEvent;

    /**
     * Say what an event means for the ledger. A driver may ask the gateway
     * for what the event itself leaves out.
     *
     * @throws GatewayUnavailableException
     */
    public function interpret(WebhookEvent $event): GatewayNotification;

    /**
     * Check that the credentials work. This never throws: the answer says
     * what is wrong.
     */
    public function testConnection(): ConnectionCheck;

    /**
     * The environment variables an admin sets to connect the gateway, by
     * name, which Settings shows. A driver that names none leaves the page
     * to point to the gateway's own documentation.
     */
    public function connectionSettings(): ConnectionSettings;

    /**
     * Create a hosted page where a donor can give. Its payments come back
     * as events carrying the fund and campaign.
     *
     * @throws GatewayUnavailableException
     */
    public function createGivingLink(GivingLinkRequest $request): GivingLink;

    /**
     * Open a hosted payment page for a gift chosen on a giving page. The
     * payment, or the subscription, carries the fund, the campaign, and the
     * donor's details, and its events hand them back.
     *
     * @throws GatewayUnavailableException
     */
    public function startCheckout(CheckoutRequest $request): CheckoutSession;

    /**
     * What the gateway keeps of a card payment, for a donor who offers to
     * cover it.
     */
    public function feeSchedule(): FeeSchedule;
}
