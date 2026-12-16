<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Actions;

use DonorOS\AuthorizeNet\Models\Checkout;
use Illuminate\Support\Facades\DB;

/**
 * Drops checkouts that were never paid, with the donor's details they
 * hold, once Authorize.net can no longer report a payment for them.
 *
 * A checkout that was paid is kept. It holds no personal detail, and it is
 * how a later charge of a recurring gift is known to belong to DonorOS.
 */
final class PruneCheckoutsAction
{
    /**
     * @return int How many were dropped.
     */
    public function handle(): int
    {
        $days = max(1, (int) config('donoros-authorize-net.prune_after_days', 45));

        return DB::transaction(fn (): int => (int) Checkout::query()
            ->whereNull('completed_at')
            ->where('created_at', '<', now()->subDays($days))
            ->delete());
    }
}
