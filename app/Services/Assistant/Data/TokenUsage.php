<?php

declare(strict_types=1);

namespace App\Services\Assistant\Data;

/**
 * What a request used, as the provider counts it. `input` leaves out what
 * was read from or written to the provider's cache, which is priced apart.
 */
final readonly class TokenUsage
{
    public function __construct(
        public int $input = 0,
        public int $output = 0,
        public int $cacheRead = 0,
        public int $cacheWrite = 0,
    ) {}

    public function total(): int
    {
        return $this->input + $this->output + $this->cacheRead + $this->cacheWrite;
    }
}
