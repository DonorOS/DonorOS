<?php

declare(strict_types=1);

use App\Models\Constituent;
use DonorOS\MatchingGifts\Actions\SeedDemoMatchesAction;
use DonorOS\MatchingGifts\Models\GiftMatch;

/*
 * Sample matches are for a public demo. An organization's own installation
 * is given none, whatever asks.
 */

it('adds no sample match to an installation that is not a demo', function () {
    Constituent::factory()->organization()->count(3)->create();

    foreach (range(1, 4) as $_) {
        recordGift(Constituent::factory()->create(), 10_000);
    }

    expect(app(SeedDemoMatchesAction::class)->handle())->toBe(0)
        ->and(GiftMatch::query()->count())->toBe(0);
});
