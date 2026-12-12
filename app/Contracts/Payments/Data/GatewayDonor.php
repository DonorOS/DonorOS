<?php

declare(strict_types=1);

namespace App\Contracts\Payments\Data;

/**
 * Who paid, as far as the gateway knows.
 */
final readonly class GatewayDonor
{
    /**
     * @param  string|null  $customerId  The gateway's identifier for its customer record.
     */
    public function __construct(
        public ?string $customerId = null,
        public ?string $email = null,
        public ?string $name = null,
    ) {}
}
