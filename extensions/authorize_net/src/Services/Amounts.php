<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Services;

use App\Exceptions\InvariantViolationException;
use App\Services\Money\MoneyService;

/**
 * Turns Authorize.net's amounts into integer cents and back, as text all
 * the way. Authorize.net writes an amount as a decimal with up to four
 * places, such as `10.29` or `10.2900`.
 */
final class Amounts
{
    public function __construct(
        private readonly MoneyService $money,
    ) {}

    /**
     * @param  string  $transactionId  The transaction the amount belongs to, for the refusal.
     *
     * @throws InvariantViolationException When the text is not an amount in whole cents.
     */
    public function toCents(?string $amount, string $transactionId): int
    {
        return $this->read($amount, "transaction {$transactionId}. Record it by hand.");
    }

    /**
     * The amount a subscription charges each time.
     *
     * @throws InvariantViolationException When the text is not an amount in whole cents.
     */
    public function ofSubscription(?string $amount, string $subscriptionId): int
    {
        return $this->read($amount, "subscription {$subscriptionId}. Check the subscription at Authorize.net.");
    }

    /**
     * @param  string  $of  What the amount belongs to and what to do about it, which ends the refusal.
     *
     * @throws InvariantViolationException
     */
    private function read(?string $amount, string $of): int
    {
        if ($amount === null || preg_match('/^([0-9]{1,13})(?:\.([0-9]{1,4}))?$/', $amount, $parts) !== 1) {
            throw new InvariantViolationException("Authorize.net gave no amount that can be read for {$of}");
        }

        $places = str_pad($parts[2] ?? '', 4, '0');

        if (substr($places, 2) !== '00') {
            throw new InvariantViolationException("Authorize.net gave an amount with a fraction of a cent for {$of}");
        }

        return $this->money->toCents($parts[1].'.'.substr($places, 0, 2));
    }

    /**
     * Cents as Authorize.net takes an amount, such as `1250.00`.
     */
    public function toDecimal(int $cents): string
    {
        return $this->money->toDecimal($cents);
    }
}
