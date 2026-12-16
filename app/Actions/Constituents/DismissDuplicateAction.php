<?php

declare(strict_types=1);

namespace App\Actions\Constituents;

use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\DuplicateDismissal;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Records that two constituents were compared and are not one, so that the
 * pair is not offered for review again. Neither record changes.
 */
final class DismissDuplicateAction
{
    /**
     * @throws InvariantViolationException
     */
    public function handle(Constituent $constituent, Constituent $other, ?User $dismissedBy = null): DuplicateDismissal
    {
        if ($constituent->is($other)) {
            throw new InvariantViolationException('A record cannot be compared with itself.');
        }

        // A pair is recorded one way round: the lower id first.
        [$first, $second] = $constituent->id < $other->id ? [$constituent, $other] : [$other, $constituent];

        return DB::transaction(function () use ($first, $second, $dismissedBy): DuplicateDismissal {
            // Both records are locked, so neither is merged away while the pair is recorded.
            $found = Constituent::query()->whereKey([$first->id, $second->id])->orderBy('id')->lockForUpdate()->pluck('id');

            if ($found->count() !== 2) {
                throw new InvariantViolationException('One of the two records no longer exists.');
            }

            return DuplicateDismissal::query()->firstOrCreate(
                ['constituent_id' => $first->id, 'other_constituent_id' => $second->id],
                ['dismissed_by' => $dismissedBy?->id],
            );
        });
    }

    /**
     * Offer the pair for review again.
     */
    public function undo(DuplicateDismissal $dismissal): void
    {
        DB::transaction(fn () => DuplicateDismissal::query()->whereKey($dismissal->getKey())->delete());
    }
}
