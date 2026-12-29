<?php

declare(strict_types=1);

namespace DonorOS\MatchingGifts\Actions;

use App\Enums\ConstituentType;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\User;
use DonorOS\MatchingGifts\Enums\MatchStatus;
use DonorOS\MatchingGifts\Models\GiftMatch;
use Illuminate\Support\Facades\DB;

/**
 * Note that a donor's employer is expected to match a gift.
 *
 * Nothing is added to the ledger: the employer's gift is recorded when it
 * arrives, by `RecordMatchReceivedAction`.
 */
final class ExpectMatchAction
{
    /**
     * @param  int|null  $amountCents  What the employer is expected to give. Null expects all of the gift that still stands.
     *
     * @throws InvariantViolationException
     */
    public function handle(Gift $gift, Constituent $employer, ?int $amountCents = null, ?User $by = null): GiftMatch
    {
        return DB::transaction(function () use ($gift, $employer, $amountCents, $by): GiftMatch {
            // Read under a lock, so that two people cannot expect the same match at once.
            $gift = Gift::query()->lockForUpdate()->findOrFail($gift->id);

            if (! $gift->isPosted() || $gift->isReversal()) {
                throw new InvariantViolationException('A match is expected for a gift that is posted, and not for a reversal.');
            }

            $standing = $gift->standingCents();

            if ($standing <= 0) {
                throw new InvariantViolationException('This gift was reversed in full, so there is nothing for an employer to match.');
            }

            if ($employer->type !== ConstituentType::Organization) {
                throw new InvariantViolationException('A match comes from an organization. Add the employer as one, and choose it here.');
            }

            if ($employer->isArchived()) {
                throw new InvariantViolationException("{$employer->display_name} is archived. Choose an employer that is in use.");
            }

            if ($employer->id === $gift->donor_id) {
                throw new InvariantViolationException('An employer matches a gift from someone else, not its own.');
            }

            $amountCents ??= $standing;

            if ($amountCents <= 0) {
                throw new InvariantViolationException('A match needs an amount above zero.');
            }

            $awaited = GiftMatch::query()
                ->open()
                ->where('gift_id', $gift->id)
                ->where('employer_id', $employer->id)
                ->exists();

            if ($awaited) {
                throw new InvariantViolationException("A match from {$employer->display_name} is already awaited for this gift.");
            }

            return GiftMatch::query()->create([
                'gift_id' => $gift->id,
                'employer_id' => $employer->id,
                'amount_cents' => $amountCents,
                'currency' => $gift->currency,
                'status' => MatchStatus::Expected,
                'created_by' => $by?->id,
            ]);
        });
    }
}
