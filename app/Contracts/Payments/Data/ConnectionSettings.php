<?php

declare(strict_types=1);

namespace App\Contracts\Payments\Data;

/**
 * The environment variables that connect a gateway, by name, so that
 * Settings can tell an admin what to set. Only the names are held here.
 */
final readonly class ConnectionSettings
{
    /**
     * @param  list<string>  $variables  Every variable to set before the gateway is connected.
     * @param  string|null  $webhookSecret  The one that holds the webhook signing secret.
     */
    public function __construct(
        public array $variables = [],
        public ?string $webhookSecret = null,
    ) {}
}
