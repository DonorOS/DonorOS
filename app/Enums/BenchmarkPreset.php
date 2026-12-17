<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The sizes of synthetic nonprofit the benchmark seeds by name.
 */
enum BenchmarkPreset: string
{
    case Small = 'small';
    case Medium = 'medium';
    case Large = 'large';

    /**
     * The constituents on file, people and organizations.
     */
    public function constituents(): int
    {
        return match ($this) {
            self::Small => 10_000,
            self::Medium => 100_000,
            self::Large => 1_000_000,
        };
    }

    /**
     * The gifts in the ledger, reversals aside.
     */
    public function gifts(): int
    {
        return match ($this) {
            self::Small => 50_000,
            self::Medium => 1_000_000,
            self::Large => 10_000_000,
        };
    }
}
