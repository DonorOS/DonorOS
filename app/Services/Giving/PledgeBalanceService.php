<?php

declare(strict_types=1);

namespace App\Services\Giving;

use App\Models\Gift;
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
        return $this->forPledges([$pledge])[$pledge->id];
    }

    /**
     * The balance of each pledge, in one query however many there are, as
     * a list of pledges such as a page of a table needs them.
     *
     * @param  iterable<Pledge>  $pledges
     * @return array<int, PledgeBalance> By pledge id.
     */
    public function forPledges(iterable $pledges): array
    {
        $pledges = collect($pledges)->keyBy('id');

        $received = $pledges->isEmpty() ? collect() : Gift::query()
            ->posted()
            ->whereIn('pledge_id', $pledges->keys())
            ->groupBy('pledge_id')
            ->toBase()
            ->selectRaw('pledge_id, sum(amount_cents) as received_cents')
            ->pluck('received_cents', 'pledge_id');

        return $pledges->map(fn (Pledge $pledge): PledgeBalance => new PledgeBalance(
            pledgeId: $pledge->id,
            currency: $pledge->currency,
            pledgedCents: $pledge->total_cents,
            receivedCents: (int) ($received->get($pledge->id) ?? 0),
        ))->all();
    }
}
