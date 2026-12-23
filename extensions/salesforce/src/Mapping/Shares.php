<?php

declare(strict_types=1);

namespace DonorOS\Salesforce\Mapping;

/**
 * Shares an amount out in whole cents, by the largest remainder.
 *
 * Each share is first rounded down to a cent. The cents left over go one
 * each to the shares that lost the most by it, and of two that lost the
 * same, to the one that comes first. The shares always add up to the
 * amount, and none is more than its own weight while the amount is no more
 * than all of the weights together.
 */
final class Shares
{
    /**
     * @param  int  $amount  The cents to share out, zero or more.
     * @param  list<int>  $weights  What each share is in proportion to, zero or more.
     * @return list<int> A share for each weight, in the same order.
     */
    public static function of(int $amount, array $weights): array
    {
        $total = array_sum($weights);

        if ($total <= 0) {
            return array_map(fn (): int => 0, $weights);
        }

        $shares = [];
        $remainders = [];

        foreach ($weights as $weight) {
            [$shares[], $remainders[]] = self::portion($amount, $weight, $total);
        }

        $first = array_keys($weights);
        usort($first, fn (int $a, int $b): int => [$remainders[$b], $a] <=> [$remainders[$a], $b]);

        foreach (array_slice($first, 0, $amount - array_sum($shares)) as $index) {
            $shares[$index]++;
        }

        return array_values($shares);
    }

    /**
     * The amount times the weight, divided by the total: the whole part and
     * the remainder. It is worked out a binary digit at a time, as the
     * product of two amounts can be more than an integer holds.
     *
     * @return array{int, int}
     */
    public static function portion(int $amount, int $weight, int $total): array
    {
        $whole = 0;
        $remainder = 0;

        for ($bit = 62; $bit >= 0; $bit--) {
            $whole *= 2;
            $remainder *= 2;

            if ((($amount >> $bit) & 1) === 1) {
                $remainder += $weight;
            }

            while ($remainder >= $total) {
                $remainder -= $total;
                $whole++;
            }
        }

        return [$whole, $remainder];
    }
}
