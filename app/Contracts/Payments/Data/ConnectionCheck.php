<?php

declare(strict_types=1);

namespace App\Contracts\Payments\Data;

/**
 * The result of asking a gateway whether its credentials work, in words a
 * person can act on.
 */
final readonly class ConnectionCheck
{
    public function __construct(
        public bool $ok,
        public string $message,
    ) {}
}
