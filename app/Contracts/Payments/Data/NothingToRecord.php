<?php

declare(strict_types=1);

namespace App\Contracts\Payments\Data;

/**
 * An event that changes nothing in the ledger, and why.
 */
final readonly class NothingToRecord implements GatewayNotification
{
    public function __construct(
        public string $reason,
    ) {}
}
