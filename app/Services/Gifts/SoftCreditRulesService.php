<?php

declare(strict_types=1);

namespace App\Services\Gifts;

use App\Actions\Gifts\Data\SoftCreditData;
use App\Exceptions\InvariantViolationException;

/**
 * The rules for soft credits that a column check cannot express.
 */
final class SoftCreditRulesService
{
    /**
     * Resolve each soft credit to an amount in cents and check it against
     * the gift it recognizes.
     *
     * @param  list<SoftCreditData>  $softCredits
     * @return list<array{SoftCreditData, int}>
     *
     * @throws InvariantViolationException
     */
    public function resolve(int $donorId, int $giftAmountCents, array $softCredits): array
    {
        $resolved = [];
        $credited = [];

        foreach ($softCredits as $softCredit) {
            $constituentId = $softCredit->constituent->id;
            $amountCents = $softCredit->amountCents ?? $giftAmountCents;

            if ($constituentId === $donorId) {
                throw new InvariantViolationException('A donor cannot be soft-credited on their own gift.');
            }

            if (in_array($constituentId, $credited, true)) {
                throw new InvariantViolationException('A constituent can hold only one soft credit on a gift.');
            }

            if (($amountCents <=> 0) !== ($giftAmountCents <=> 0) || abs($amountCents) > abs($giftAmountCents)) {
                throw new InvariantViolationException(
                    'A soft credit must have the same sign as the gift and be no larger than the gift amount.',
                );
            }

            $credited[] = $constituentId;
            $resolved[] = [$softCredit, $amountCents];
        }

        return $resolved;
    }
}
