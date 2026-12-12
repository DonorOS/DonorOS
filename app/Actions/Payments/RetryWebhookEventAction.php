<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\Actions\Payments\Data\WebhookResult;
use App\Exceptions\GatewayUnavailableException;
use App\Exceptions\InvariantViolationException;
use App\Models\PaymentWebhookEvent;
use App\Services\Payments\PaymentGatewayManager;

/**
 * Works a failed event again. The event is read back from the gateway by
 * its identifier, so what is applied is what the gateway holds, and an
 * event that has since been dealt with is left alone.
 */
final class RetryWebhookEventAction
{
    public function __construct(
        private readonly PaymentGatewayManager $gateways,
        private readonly ProcessWebhookEventAction $process,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(PaymentWebhookEvent $record): WebhookResult
    {
        if (! $record->canBeRetried()) {
            throw new InvariantViolationException('This event has already been dealt with.');
        }

        $gateway = $this->gateways->find($record->provider);

        if ($gateway === null) {
            throw new InvariantViolationException("DonorOS no longer receives events from {$record->provider}.");
        }

        try {
            $event = $gateway->retrieveEvent($record->external_event_id);
        } catch (GatewayUnavailableException $exception) {
            throw new InvariantViolationException($exception->getMessage(), previous: $exception);
        }

        return $this->process->handle($gateway, $record, $event);
    }
}
