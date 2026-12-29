<?php

declare(strict_types=1);

namespace DonorOS\MatchingGifts\Actions;

use App\Exceptions\InvariantViolationException;
use DateTimeInterface;
use DonorOS\MatchingGifts\Enums\MatchStatus;
use DonorOS\MatchingGifts\Models\GiftMatch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Note the day a match was requested of the employer.
 */
final class MarkMatchSubmittedAction
{
    /**
     * @throws InvariantViolationException
     */
    public function handle(GiftMatch $match, DateTimeInterface|string $on): GiftMatch
    {
        return DB::transaction(function () use ($match, $on): GiftMatch {
            $match = GiftMatch::query()->lockForUpdate()->findOrFail($match->id);

            if ($match->status !== MatchStatus::Expected) {
                throw new InvariantViolationException("This match is already marked {$match->status->getLabel()}.");
            }

            $on = Carbon::parse($on)->startOfDay();

            if ($on->isFuture()) {
                throw new InvariantViolationException('A match is marked submitted on the day it was sent, or after.');
            }

            $match->update(['status' => MatchStatus::Submitted, 'submitted_on' => $on]);

            return $match;
        });
    }
}
