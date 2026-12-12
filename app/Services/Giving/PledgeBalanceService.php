<?php

declare(strict_types=1);

namespace App\Services\Giving;

use App\Models\Pledge;
use App\Services\Giving\Data\PledgeBalance;

/**
 * Computes what has been received against a pledge.
 *
 * An installment is a posted gift that names the pledge. A reversal carries
 * its original's pledge, so a refunded installment reopens the balance.
 */
final class PledgeBalanceService
{
    public function for(Pledge $pledge): PledgeBalance
    {
        return new PledgeBalance(
            pledgeId: $pledge->id,
            currency: $pledge->currency,
            pledgedCents: $pledge->total_cents,
            receivedCents: (int) $pledge->gifts()->posted()->sum('amount_cents'),
        );
    }
}
