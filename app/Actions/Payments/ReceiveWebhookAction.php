<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\Actions\Payments\Data\WebhookResult;
use App\Contracts\Payments\PaymentGateway;
use App\Enums\WebhookEventStatus;
use App\Exceptions\GatewayUnavailableException;
use App\Exceptions\InvalidWebhookException;
use App\Models\PaymentWebhookEvent;
use Illuminate\Support\Facades\DB;

/**
 * Takes a webhook from a payment gateway.
 *
 * The signature is verified before anything in the body is read. The event
 * is then written to the ledger of events under the gateway's own
 * identifier, which is unique there, so a second delivery finds the first
 * and does not start again. Only then is it worked.
 */
final class ReceiveWebhookAction
{
    public function __construct(
        private readonly ProcessWebhookEventAction $process,
    ) {}

    /**
     * @throws InvalidWebhookException
     * @throws GatewayUnavailableException When the gateway has no signing secret to verify with.
     */
    public function handle(PaymentGateway $gateway, string $payload, ?string $signature): WebhookResult
    {
        $event = $gateway->verifyWebhook($payload, $signature);

        DB::table('payment_webhook_events')->insertOrIgnore([
            'provider' => $event->provider,
            'external_event_id' => $event->id,
            'type' => $event->type,
            'livemode' => $event->livemode,
            'status' => WebhookEventStatus::Received->value,
            'payload_hash' => $event->payloadHash,
            'attempts' => 0,
            'received_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $record = PaymentWebhookEvent::query()
            ->where('provider', $event->provider)
            ->where('external_event_id', $event->id)
            ->firstOrFail();

        return $this->process->handle($gateway, $record, $event);
    }
}
