<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Enums\WebhookEventStatus;
use App\Models\PaymentWebhookEvent;
use App\Services\Payments\Data\GatewayStatus;
use Illuminate\Database\Eloquent\Collection;

/**
 * What the Settings page shows about payments: how the gateway is
 * connected, and what its recent events came to.
 */
final class PaymentActivityService
{
    public function __construct(
        private readonly PaymentGatewayManager $gateways,
    ) {}

    public function status(): GatewayStatus
    {
        $gateway = $this->gateways->default();

        return new GatewayStatus(
            label: $gateway->label(),
            mode: $gateway->mode(),
            webhookUrl: $this->gateways->webhookUrl($gateway),
            canVerifyWebhooks: $gateway->canVerifyWebhooks(),
            events: $gateway->handledEvents(),
            settings: $gateway->connectionSettings(),
        );
    }

    /**
     * The latest events, newest first.
     *
     * @return Collection<int, PaymentWebhookEvent>
     */
    public function recent(int $limit = 12): Collection
    {
        return PaymentWebhookEvent::query()->orderByDesc('received_at')->orderByDesc('id')->limit($limit)->get();
    }

    /**
     * How many events failed and are waiting for someone.
     */
    public function failedCount(): int
    {
        return PaymentWebhookEvent::query()->where('status', WebhookEventStatus::Failed)->count();
    }
}
