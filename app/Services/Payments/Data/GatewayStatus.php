<?php

declare(strict_types=1);

namespace App\Services\Payments\Data;

use App\Contracts\Payments\Data\ConnectionSettings;
use App\Enums\GatewayMode;

/**
 * How a payment gateway is connected, for the Settings page.
 */
final readonly class GatewayStatus
{
    /**
     * @param  string  $provider  The name the gateway's gifts and events are stored under.
     * @param  bool  $isDefault  Whether the giving pages hand donors to this gateway.
     * @param  string  $webhookUrl  The address the gateway sends its events to.
     * @param  bool  $canVerifyWebhooks  Whether a signing secret is set. Without one, every event is refused.
     * @param  list<string>  $events  The events the gateway should be set to send.
     * @param  ConnectionSettings  $settings  The environment variables that connect it, by name.
     */
    public function __construct(
        public string $provider,
        public bool $isDefault,
        public string $label,
        public GatewayMode $mode,
        public string $webhookUrl,
        public bool $canVerifyWebhooks,
        public array $events,
        public ConnectionSettings $settings,
    ) {}
}
