<?php

declare(strict_types=1);

namespace DonorOS\MatchingGifts;

use App\Contracts\Extensions\DonorOSExtension;
use App\Events\ConstituentMerged;
use App\Events\GiftReversed;
use App\Providers\ExtensionServiceProvider;
use DonorOS\MatchingGifts\Listeners\CloseMatchesOfReversedGift;
use DonorOS\MatchingGifts\Listeners\FollowMergedEmployer;
use DonorOS\MatchingGifts\Livewire\GiftMatches;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

/**
 * Wires Matching Gifts into DonorOS. Everything here but the migrations
 * runs only while the extension is enabled.
 */
final class MatchingGiftsServiceProvider extends ExtensionServiceProvider
{
    protected function makeExtension(): DonorOSExtension
    {
        return new MatchingGiftsExtension;
    }

    protected function migrations(): string
    {
        return __DIR__.'/../database/migrations';
    }

    protected function bootExtension(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'donoros-matching-gifts');

        Livewire::component('donoros-matching-gifts.gift-matches', GiftMatches::class);

        // What happens to a gift or an employer in the core is followed here.
        Event::listen(GiftReversed::class, CloseMatchesOfReversedGift::class);
        Event::listen(ConstituentMerged::class, FollowMergedEmployer::class);
    }
}
