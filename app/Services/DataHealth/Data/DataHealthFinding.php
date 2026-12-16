<?php

declare(strict_types=1);

namespace App\Services\DataHealth\Data;

/**
 * What one check found: how many, and the words to show beside the number.
 */
final readonly class DataHealthFinding
{
    public function __construct(
        public string $key,
        public string $label,
        public string $description,
        public int $count,
    ) {}
}
