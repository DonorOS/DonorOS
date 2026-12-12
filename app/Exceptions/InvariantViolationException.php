<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;

/**
 * Thrown when an action is asked to do something the domain rules forbid,
 * such as posting a gift whose designations do not total its amount.
 *
 * The message is written for the person who made the request and is safe to
 * show in the interface.
 */
class InvariantViolationException extends DomainException
{
    public static function unbalancedDesignations(int $giftId, int $designatedCents, int $amountCents, string $currency): self
    {
        return new self(sprintf(
            'Gift %d cannot be posted: its designations total %s but the gift amount is %s.',
            $giftId,
            self::money($designatedCents, $currency),
            self::money($amountCents, $currency),
        ));
    }

    public static function reversalExceedsRemaining(int $giftId, int $requestedCents, int $remainingCents, string $currency): self
    {
        return new self(sprintf(
            'Gift %d cannot be reversed by %s: only %s of it remains.',
            $giftId,
            self::money($requestedCents, $currency),
            self::money($remainingCents, $currency),
        ));
    }

    public static function batchCountMismatch(int $batchId, int $expected, int $actual): self
    {
        return new self(sprintf(
            'Batch %d is out of balance: it holds %d gifts but %d were expected.',
            $batchId,
            $actual,
            $expected,
        ));
    }

    public static function batchTotalMismatch(int $batchId, int $expectedCents, int $actualCents, string $currency): self
    {
        return new self(sprintf(
            'Batch %d is out of balance: its gifts total %s but %s was expected.',
            $batchId,
            self::money($actualCents, $currency),
            self::money($expectedCents, $currency),
        ));
    }

    /**
     * Format cents as a decimal amount with integer arithmetic, such as "1,050.00 USD".
     */
    private static function money(int $cents, string $currency): string
    {
        return sprintf(
            '%s%s.%02d %s',
            $cents < 0 ? '-' : '',
            number_format(intdiv(abs($cents), 100)),
            abs($cents) % 100,
            $currency,
        );
    }
}
