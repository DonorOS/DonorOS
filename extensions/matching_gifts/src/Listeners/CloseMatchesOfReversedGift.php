<?php

declare(strict_types=1);

namespace DonorOS\MatchingGifts\Listeners;

use App\Events\GiftReversed;
use App\Models\Gift;
use DonorOS\MatchingGifts\Actions\CloseMatchAction;

/**
 * A gift that was reversed in full has nothing left for an employer to
 * match, so what was still awaited for it is marked as not coming. A gift
 * reversed in part keeps its matches for a person to look at.
 */
final class CloseMatchesOfReversedGift
{
    public function __construct(private readonly CloseMatchAction $close) {}

    public function handle(GiftReversed $event): void
    {
        $gift = Gift::query()->find($event->reversesGiftId);

        if ($gift !== null && $gift->standingCents() <= 0) {
            $this->close->forReversedGift($gift->id);
        }
    }
}
