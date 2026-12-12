<?php

declare(strict_types=1);

namespace App\Services\Gifts;

use InvalidArgumentException;

/**
 * Splits a whole number of cents in proportion to a set of weights, so that
 * the parts always total the amount. Integer arithmetic only.
 */
final class SplitAllocationService
{
    /**
     * Allocate by the largest remainder method: each part is rounded down,
     * and the cents left over go one at a time to the parts that lost the
     * largest fraction, earliest first.
     *
     * A part never exceeds its weight when the total does not exceed the sum
     * of the weights, which is what lets a refund be shared out across what
     * remains of each designation.
     *
     * @param  list<int>  $weights  Not negative, and not all zero.
     * @return list<int> One part per weight, in the same order.
     */
    public function allocate(int $totalCents, array $weights): array
    {
        if ($totalCents < 0) {
            throw new InvalidArgumentException('The amount to allocate cannot be negative.');
        }

        $weightTotal = 0;

        foreach ($weights as $weight) {
            if ($weight < 0) {
                throw new InvalidArgumentException('A weight cannot be negative.');
            }

            $weightTotal += $weight;
        }

        if ($weightTotal === 0) {
            throw new InvalidArgumentException('At least one weight must be greater than zero.');
        }

        $parts = [];
        $remainders = [];

        foreach ($weights as $index => $weight) {
            [$parts[$index], $remainders[$index]] = $this->multiplyThenDivide($totalCents, $weight, $weightTotal);
        }

        $left = $totalCents - array_sum($parts);

        // Largest fraction first. Equal fractions keep their original order.
        $order = array_keys($remainders);
        usort($order, fn (int $a, int $b): int => [$remainders[$b], $a] <=> [$remainders[$a], $b]);

        foreach (array_slice($order, 0, $left) as $index) {
            $parts[$index]++;
        }

        return array_values($parts);
    }

    /**
     * The quotient and remainder of ($a * $b) / $divisor, computed without
     * forming the product, which can exceed a 64-bit integer for large gifts.
     *
     * @return array{int, int}
     */
    private function multiplyThenDivide(int $a, int $b, int $divisor): array
    {
        $quotient = intdiv($a, $divisor) * $b;
        $a %= $divisor;

        $partial = 0;
        $remainder = 0;

        for ($bit = 62; $bit >= 0; $bit--) {
            $partial *= 2;
            $remainder *= 2;

            if ($remainder >= $divisor) {
                $remainder -= $divisor;
                $partial++;
            }

            if (($b >> $bit) & 1) {
                $remainder += $a;

                if ($remainder >= $divisor) {
                    $remainder -= $divisor;
                    $partial++;
                }
            }
        }

        return [$quotient + $partial, $remainder];
    }
}
