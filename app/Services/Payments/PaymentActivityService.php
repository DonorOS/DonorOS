<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Payments\PaymentGateway;
use App\Enums\WebhookEventStatus;
use App\Models\PaymentWebhookEvent;
use App\Services\Payments\Data\GatewayStatus;
use Illuminate\Database\Eloquent\Collection;

/**
 * What the Settings page shows about payments: how each gateway is
 * connected, and what the recent events came to.
 */
final class PaymentActivityService
{
    public function __construct(
        private readonly PaymentGatewayManager $gateways,
    ) {}

    /**
     * The gateway the giving pages hand donors to, then every other
     * gateway that is connected. An organization that moves to another
     * gateway keeps the one it left: recurring gifts that began there, and
     * refunds of its gifts, still arrive from it.
     *
     * A gateway that is registered and not connected is left out, unless it
     * is the one in use, which is shown with how to connect it.
     *
     * @return list<GatewayStatus>
     */
    public function gateways(): array
    {
        $default = $this->gateways->default();
        $statuses = [$this->status($default, isDefault: true)];

        foreach ($this->gateways->providers() as $provider) {
            $gateway = $provider === $default->provider() ? null : $this->gateways->find($provider);

            if ($gateway !== null && $gateway->mode()->isConfigured()) {
                $statuses[] = $this->status($gateway, isDefault: false);
            }
        }

        return $statuses;
    }

    /**
     * What each registered gateway is called, by the name its events are
     * stored under. An event from a gateway that is no longer registered
     * has no entry, and is shown under the name it was stored with.
     *
     * @return array<string, string>
     */
    public function labels(): array
    {
        $labels = [];

        foreach ($this->gateways->providers() as $provider) {
            $labels[$provider] = $this->gateways->find($provider)?->label() ?? $provider;
        }

        return $labels;
    }

    /**
     * Whether the activity needs to say which gateway each event came
     * from: more than one is shown, or an event came from one that is not.
     *
     * @param  list<GatewayStatus>  $gateways
     * @param  Collection<int, PaymentWebhookEvent>  $events
     */
    public function spansGateways(array $gateways, Collection $events): bool
    {
        $shown = array_column($gateways, 'provider');

        return count($shown) > 1
            || $events->contains(fn (PaymentWebhookEvent $event): bool => ! in_array($event->provider, $shown, true));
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

    private function status(PaymentGateway $gateway, bool $isDefault): GatewayStatus
    {
        return new GatewayStatus(
            provider: $gateway->provider(),
            isDefault: $isDefault,
            label: $gateway->label(),
            mode: $gateway->mode(),
            webhookUrl: $this->gateways->webhookUrl($gateway),
            canVerifyWebhooks: $gateway->canVerifyWebhooks(),
            events: $gateway->handledEvents(),
            settings: $gateway->connectionSettings(),
        );
    }
}
