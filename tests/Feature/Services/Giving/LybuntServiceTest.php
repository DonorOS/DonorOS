<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\ReversalReason;
use App\Enums\SoftCreditType;
use App\Models\Constituent;
use App\Services\Giving\Data\LapsedDonor;
use App\Services\Giving\Data\Period;
use App\Services\Giving\LybuntService;

it('lists the donors who gave last year and not this year, largest first', function () {
    $lapsedSmall = Constituent::factory()->create();
    $lapsedLarge = Constituent::factory()->organization()->create();
    $renewed = Constituent::factory()->create();
    $newThisYear = Constituent::factory()->create();
    $longLapsed = Constituent::factory()->create();
    recordGift($lapsedSmall, 30_000, giftDate: '2025-03-01');
    recordGift($lapsedSmall, 20_000, giftDate: '2025-11-20');
    recordGift($lapsedLarge, 100_000, giftDate: '2025-06-30');
    recordGift($renewed, 10_000, giftDate: '2025-05-05');
    recordGift($renewed, 5_000, giftDate: '2026-05-05');
    recordGift($newThisYear, 40_000, giftDate: '2026-02-02');
    recordGift($longLapsed, 75_000, giftDate: '2024-12-31');

    $lapsed = app(LybuntService::class)->forYear(2026);

    expect($lapsed->pluck('previousCents', 'constituentId')->all())->toBe([
        $lapsedLarge->id => 100_000,
        $lapsedSmall->id => 50_000,
    ]);
});

it('reports when each lapsed donor last gave', function () {
    $donor = Constituent::factory()->create();
    recordGift($donor, 30_000, giftDate: '2025-03-01');
    recordGift($donor, 20_000, giftDate: '2025-11-20');
    $returned = recordGift($donor, 9_000, giftDate: '2025-12-28');
    app(ReverseGiftAction::class)->handle($returned, ReversalReason::ReturnedPayment, reversedOn: '2025-12-30');

    $lapsed = app(LybuntService::class)->forYear(2026)->sole();

    expect($lapsed->constituentId)->toBe($donor->id)
        ->and($lapsed->currency)->toBe('USD')
        ->and($lapsed->previousCents)->toBe(50_000)
        ->and($lapsed->lastGiftOn->format('Y-m-d'))->toBe('2025-11-20');
});

it('counts a donor as lapsed when this year\'s only gift was reversed', function () {
    $donor = Constituent::factory()->create();
    recordGift($donor, 25_000, giftDate: '2025-04-01');
    $returned = recordGift($donor, 7_500, giftDate: '2026-04-01');
    app(ReverseGiftAction::class)->handle($returned, ReversalReason::ReturnedPayment, reversedOn: '2026-04-09');

    $lapsed = app(LybuntService::class)->forYear(2026);

    expect($lapsed->pluck('constituentId')->all())->toBe([$donor->id]);
});

it('does not list someone whose giving last year was reversed in full', function () {
    $donor = Constituent::factory()->create();
    $refunded = recordGift($donor, 8_000, giftDate: '2025-04-01');
    app(ReverseGiftAction::class)->handle($refunded, ReversalReason::Refund, reversedOn: '2025-04-20');

    $lapsed = app(LybuntService::class)->forYear(2026);

    expect($lapsed->all())->toBe([]);
});

it('does not treat soft credit as giving', function () {
    $advisor = Constituent::factory()->create();
    $sponsor = Constituent::factory()->organization()->create();
    recordGift($sponsor, 500_000, giftDate: '2025-05-05', softCredits: [new SoftCreditData($advisor, SoftCreditType::DafAdvisor)]);
    recordGift($sponsor, 500_000, giftDate: '2026-05-05');

    $lapsed = app(LybuntService::class)->forYear(2026);

    expect($lapsed->all())->toBe([]);
});

it('does not count a draft as a gift this year', function () {
    $donor = Constituent::factory()->create();
    recordGift($donor, 10_000, giftDate: '2025-04-01');
    recordGift($donor, 10_000, giftDate: '2026-04-01', asDraft: true);

    $lapsed = app(LybuntService::class)->forYear(2026);

    expect($lapsed->pluck('constituentId')->all())->toBe([$donor->id]);
});

it('compares any two periods, such as fiscal years', function () {
    $lapsed = Constituent::factory()->create();
    $renewed = Constituent::factory()->create();
    recordGift($lapsed, 10_000, giftDate: '2025-07-01');
    recordGift($renewed, 10_000, giftDate: '2026-06-30');
    recordGift($renewed, 10_000, giftDate: '2026-07-01');

    $found = app(LybuntService::class)->between(
        Period::between('2025-07-01', '2026-06-30'),
        Period::between('2026-07-01', '2027-06-30'),
    );

    expect($found->pluck('constituentId')->all())->toBe([$lapsed->id]);
});

it('counts the lapsed donors without loading them, in one currency or in any', function () {
    $lapsed = Constituent::factory()->count(3)->create();
    $lapsedAbroad = Constituent::factory()->create();
    $renewed = Constituent::factory()->create();
    $lapsed->each(fn (Constituent $donor) => recordGift($donor, 10_000, giftDate: '2025-04-01'));
    recordGift($lapsedAbroad, 10_000, giftDate: '2025-04-01', currency: 'CAD');
    recordGift($renewed, 10_000, giftDate: '2025-04-01');
    recordGift($renewed, 10_000, giftDate: '2026-04-01');

    $service = app(LybuntService::class);
    [$previous, $current] = [Period::year(2025), Period::year(2026)];

    expect($service->count($previous, $current))->toBe(4)
        ->and($service->count($previous, $current))->toBe($service->between($previous, $current)->count())
        ->and($service->count($previous, $current, 'USD'))->toBe(3)
        ->and($service->count($previous, $current, 'CAD'))->toBe(1)
        ->and($service->count($previous, $current, 'EUR'))->toBe(0);
});

it('gives the lapsed donors as a query that a caller filters and pages', function () {
    $small = Constituent::factory()->create();
    $large = Constituent::factory()->create();
    recordGift($small, 5_000, giftDate: '2025-04-01');
    recordGift($large, 90_000, giftDate: '2025-09-01');

    $rows = app(LybuntService::class)->lapsedQuery(Period::year(2025), Period::year(2026))
        ->where('cents', '>=', 50_000)
        ->get();

    $donor = LapsedDonor::fromRow($rows->sole());

    expect($donor->constituentId)->toBe($large->id)
        ->and($donor->currency)->toBe('USD')
        ->and($donor->previousCents)->toBe(90_000)
        ->and($donor->lastGiftOn->toDateString())->toBe('2025-09-01');
});
