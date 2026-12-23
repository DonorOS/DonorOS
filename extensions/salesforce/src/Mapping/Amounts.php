<?php

declare(strict_types=1);

namespace DonorOS\Salesforce\Mapping;

use App\Services\Money\MoneyService;

/**
 * Salesforce's amounts and percentages as whole numbers, read from the
 * exact text of each and never through a float.
 */
final readonly class Amounts
{
    /**
     * What a whole, 100 percent, comes to in the units percent() gives.
     */
    public const int WHOLE = 100_000_000;

    public function __construct(private MoneyService $money) {}

    /**
     * An amount in cents, with its sign. Null when it is blank, or holds
     * less than a cent and so is no amount of money.
     */
    public function cents(string $amount): ?int
    {
        $isNegative = str_starts_with($amount, '-');
        $digits = $isNegative ? substr($amount, 1) : $amount;

        if (! $this->money->isValid($digits)) {
            return null;
        }

        return $isNegative ? -$this->money->toCents($digits) : $this->money->toCents($digits);
    }

    /**
     * Cents as the text an import reads.
     */
    public function text(int $cents): string
    {
        return $this->money->toDecimal($cents);
    }

    /**
     * A percentage in millionths of a percent, which is as finely as NPSP
     * keeps one. Null when it is blank, negative, or more than the whole.
     */
    public function percent(string $percent): ?int
    {
        if (preg_match('/\A(\d{1,3})(?:\.(\d+))?\z/', $percent, $parts) !== 1) {
            return null;
        }

        $millionths = (int) $parts[1] * 1_000_000 + (int) str_pad(substr($parts[2] ?? '', 0, 6), 6, '0');

        return $millionths > self::WHOLE ? null : $millionths;
    }
}
