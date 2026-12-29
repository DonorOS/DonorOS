<?php

declare(strict_types=1);

namespace DonorOS\MatchingGifts\Listeners;

use App\Events\ConstituentMerged;
use DonorOS\MatchingGifts\Actions\FollowMergedEmployerAction;

final class FollowMergedEmployer
{
    public function __construct(private readonly FollowMergedEmployerAction $follow) {}

    public function handle(ConstituentMerged $event): void
    {
        $this->follow->handle($event->constituentId, $event->mergedConstituentId);
    }
}
