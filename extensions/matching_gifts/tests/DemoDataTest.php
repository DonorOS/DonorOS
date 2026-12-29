<?php

declare(strict_types=1);

use App\Enums\SoftCreditType;
use App\Models\Constituent;
use App\Models\Gift;
use DonorOS\MatchingGifts\Actions\SeedDemoMatchesAction;
use DonorOS\MatchingGifts\Enums\MatchStatus;
use DonorOS\MatchingGifts\MatchingGiftsExtension;
use DonorOS\MatchingGifts\Models\GiftMatch;
use Tests\Fixtures\Demo\BootsInDemoMode;

uses(BootsInDemoMode::class);

/*
 * A public demo starts with a match at each stage, made through the
 * extension's own actions from the sample nonprofit's records.
 */

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');

    $this->employers = collect(['Halden Tool Works', 'Brightwater Dental', 'Larch Street Bakery'])
        ->map(fn (string $name) => Constituent::factory()->organization()->create(['organization_name' => $name]));

    $this->gifts = collect([40, 30, 20, 10])
        ->map(fn (int $daysAgo) => recordGift(Constituent::factory()->create(), 10_000, giftDate: today()->subDays($daysAgo)));
});

it('adds a match at each stage from the latest gifts of people', function () {
    // An organization's gift is not one an employer matches, however recent.
    recordGift($this->employers[2], 50_000, giftDate: today());

    app(MatchingGiftsExtension::class)->seedDemoData();

    $matches = GiftMatch::query()->with(['gift', 'receivedGift.softCredits'])->orderBy('id')->get();

    expect($matches->pluck('status')->all())
        ->toBe([MatchStatus::Expected, MatchStatus::Submitted, MatchStatus::Received, MatchStatus::NotComing])
        ->and($matches->pluck('gift_id')->all())->toBe($this->gifts->reverse()->pluck('id')->values()->all())
        ->and($matches[1]->submitted_on?->toDateString())->toBe('2026-11-22')
        ->and($matches[3]->closed_reason)->toBe(SeedDemoMatchesAction::NOT_COMING);

    $employersGift = $matches[2]->receivedGift;

    expect($employersGift)
        ->donor_id->toBe($this->employers[0]->id)
        ->amount_cents->toBe(10_000)
        ->check_number->toBe(SeedDemoMatchesAction::CHECK_NUMBER)
        ->isPosted()->toBeTrue()
        ->and($employersGift->softCredits->sole())
        ->constituent_id->toBe($matches[2]->gift->donor_id)
        ->type->toBe(SoftCreditType::EmployerMatch);
});

it('adds them once, however often it is asked', function () {
    $extension = app(MatchingGiftsExtension::class);

    $extension->seedDemoData();
    $extension->seedDemoData();

    expect(GiftMatch::query()->count())->toBe(4)
        ->and(Gift::query()->count())->toBe(5);
});

it('adds none where the sample records are too few, and fails nothing', function () {
    $this->employers[2]->forceFill(['archived_at' => now()])->save();

    expect(app(SeedDemoMatchesAction::class)->handle())->toBe(0)
        ->and(GiftMatch::query()->count())->toBe(0);
});
