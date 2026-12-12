<?php

declare(strict_types=1);

namespace App\Contracts\Payments\Data;

/**
 * A giving page the gateway created, and where it is.
 */
final readonly class GivingLink
{
    public function __construct(
        public string $id,
        public string $url,
    ) {}
}
