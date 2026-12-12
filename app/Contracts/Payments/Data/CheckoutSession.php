<?php

declare(strict_types=1);

namespace App\Contracts\Payments\Data;

/**
 * A payment page the gateway opened for one donor, and where it is.
 */
final readonly class CheckoutSession
{
    public function __construct(
        public string $id,
        public string $url,
    ) {}
}
