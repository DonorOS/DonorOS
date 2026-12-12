<?php

declare(strict_types=1);

namespace App\Actions\Pledges;

use App\Enums\PledgeStatus;
use App\Models\Pledge;
use App\Services\Giving\PledgeBalanceService;
use Illuminate\Support\Facades\DB;

/**
 * Keeps a pledge's status in step with what has been received against it.
 *
 * A pledge is fulfilled when nothing remains, and active again if a reversal
 * reopens its balance. A pledge that was written off or canceled is left alone.
 *
 * The pledge is locked while its balance is read, so two installments posted
 * at the same moment cannot leave a paid pledge marked active.
 */
final class SyncPledgeStatusAction
{
    public function __construct(
        private readonly PledgeBalanceService $balances,
    ) {}

    public function handle(Pledge $pledge): Pledge
    {
        return DB::transaction(function () use ($pledge): Pledge {
            $pledge = Pledge::query()->whereKey($pledge->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($pledge->status, [PledgeStatus::Active, PledgeStatus::Fulfilled], true)) {
                return $pledge;
            }

            $status = $this->balances->for($pledge)->isFulfilled
                ? PledgeStatus::Fulfilled
                : PledgeStatus::Active;

            if ($pledge->status !== $status) {
                $pledge->update(['status' => $status]);
            }

            return $pledge;
        });
    }
}
