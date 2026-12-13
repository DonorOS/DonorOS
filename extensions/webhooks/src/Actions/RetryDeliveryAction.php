<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Actions;

use App\Exceptions\InvariantViolationException;
use DonorOS\Webhooks\Enums\DeliveryStatus;
use DonorOS\Webhooks\Jobs\DeliverWebhook;
use DonorOS\Webhooks\Models\WebhookDelivery;
use Illuminate\Support\Facades\DB;

/**
 * Sends a failed delivery once more, by hand. It carries the same
 * identifier, so a receiver that saw it before can tell.
 */
final class RetryDeliveryAction
{
    /**
     * @throws InvariantViolationException
     */
    public function handle(WebhookDelivery $delivery): WebhookDelivery
    {
        return DB::transaction(function () use ($delivery): WebhookDelivery {
            $delivery = WebhookDelivery::query()->whereKey($delivery->getKey())->lockForUpdate()->firstOrFail();

            if ($delivery->status !== DeliveryStatus::Failed) {
                throw new InvariantViolationException('Only a delivery that failed can be sent again.');
            }

            $delivery->forceFill([
                'status' => DeliveryStatus::Pending,
                'next_attempt_at' => null,
            ])->save();

            DeliverWebhook::dispatch($delivery, $delivery->attempts + 1)->afterCommit();

            return $delivery;
        });
    }
}
