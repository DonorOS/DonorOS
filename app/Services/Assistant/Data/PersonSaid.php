<?php

declare(strict_types=1);

namespace App\Services\Assistant\Data;

/**
 * What the person asked, and what they were looking at when they did.
 */
final readonly class PersonSaid
{
    public function __construct(
        public string $text,
        public string $context,
    ) {}
}
