<?php

declare(strict_types=1);

namespace DonorOS\MatchingGifts\Actions;

use App\Exceptions\InvariantViolationException;
use DonorOS\MatchingGifts\Enums\MatchStatus;
use DonorOS\MatchingGifts\Models\GiftMatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Note that a match is not coming, and why. The row is kept as the record
 * of what was expected.
 */
final class CloseMatchAction
{
    /**
     * The most a reason may hold.
     */
    public const int REASON_LENGTH = 200;

    /**
     * What is kept when the donor's gift is reversed in full.
     */
    public const string GIFT_REVERSED = 'The gift was reversed.';

    /**
     * @throws InvariantViolationException
     */
    public function handle(GiftMatch $match, string $reason): GiftMatch
    {
        $reason = Str::squish($reason);

        if ($reason === '') {
            throw new InvariantViolationException('Say why the match is not coming.');
        }

        if (mb_strlen($reason) > self::REASON_LENGTH) {
            throw new InvariantViolationException('Keep the reason to '.self::REASON_LENGTH.' characters.');
        }

        return DB::transaction(function () use ($match, $reason): GiftMatch {
            $match = GiftMatch::query()->lockForUpdate()->findOrFail($match->id);

            if (! $match->status->isOpen()) {
                throw new InvariantViolationException("This match is already marked {$match->status->getLabel()}.");
            }

            $match->update(['status' => MatchStatus::NotComing, 'closed_reason' => $reason]);

            return $match;
        });
    }

    /**
     * Close every match still awaited for a gift that no longer stands.
     *
     * @return int How many were closed.
     */
    public function forReversedGift(int $giftId): int
    {
        return DB::transaction(fn (): int => GiftMatch::query()
            ->open()
            ->where('gift_id', $giftId)
            ->update(['status' => MatchStatus::NotComing, 'closed_reason' => self::GIFT_REVERSED]));
    }
}
