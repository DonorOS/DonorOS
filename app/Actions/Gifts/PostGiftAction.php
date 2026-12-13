<?php

declare(strict_types=1);

namespace App\Actions\Gifts;

use App\Actions\Pledges\SyncPledgeStatusAction;
use App\Enums\GiftBatchStatus;
use App\Enums\GiftStatus;
use App\Events\GiftPosted;
use App\Events\GiftReversed;
use App\Exceptions\InvariantViolationException;
use App\Models\Gift;
use App\Models\User;
use App\Services\Events\DomainEventDispatcher;
use Illuminate\Support\Facades\DB;

/**
 * Makes a draft gift part of the ledger.
 *
 * This is the one transition into the posted state. It locks the gift,
 * confirms that the designations total the gift amount with the gift's sign,
 * and sets the posted state. PostgreSQL repeats the check in a trigger.
 * Nothing that could break the balance is permitted afterwards.
 */
final class PostGiftAction
{
    public function __construct(
        private readonly SyncPledgeStatusAction $syncPledgeStatus,
        private readonly DomainEventDispatcher $events,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(Gift $gift, ?User $postedBy = null): Gift
    {
        return DB::transaction(function () use ($gift, $postedBy): Gift {
            $gift = Gift::query()->whereKey($gift->getKey())->lockForUpdate()->firstOrFail();

            if ($gift->isPosted()) {
                throw new InvariantViolationException("Gift {$gift->id} is already posted.");
            }

            if ($gift->batch !== null && $gift->batch->status !== GiftBatchStatus::Posted) {
                throw new InvariantViolationException("Gift {$gift->id} belongs to batch {$gift->batch->id} and is posted with it.");
            }

            $this->assertDesignationsBalance($gift);

            $gift->forceFill([
                'status' => GiftStatus::Posted,
                'posted_at' => now(),
                'posted_by' => $postedBy?->id,
            ])->save();

            if ($gift->pledge !== null) {
                $this->syncPledgeStatus->handle($gift->pledge);
            }

            $this->events->raise($gift->isReversal() ? GiftReversed::from($gift) : GiftPosted::from($gift));

            return $gift;
        });
    }

    private function assertDesignationsBalance(Gift $gift): void
    {
        $amounts = $gift->designations()->pluck('amount_cents');
        $designatedCents = (int) $amounts->sum();

        $hasWrongSign = $amounts->contains(
            fn (int $amountCents): bool => ($amountCents <=> 0) !== ($gift->amount_cents <=> 0),
        );

        if ($designatedCents !== $gift->amount_cents || $hasWrongSign) {
            throw InvariantViolationException::unbalancedDesignations(
                $gift->id,
                $designatedCents,
                $gift->amount_cents,
                $gift->currency,
            );
        }
    }
}
