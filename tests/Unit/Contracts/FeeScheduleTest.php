<?php

declare(strict_types=1);

use App\Contracts\Payments\Data\FeeSchedule;

it('adds what leaves the gift whole after the fee, in whole cents', function (int $giftCents, int $feeCents) {
    $schedule = new FeeSchedule(290, 30);

    expect($schedule->toCover($giftCents))->toBe($feeCents);

    // The gateway keeps its share of the larger amount, rounded to the cent.
    $charged = $giftCents + $feeCents;
    $kept = intdiv($charged * 290 + 5_000, 10_000) + 30;

    expect($charged - $kept)->toBeGreaterThanOrEqual($giftCents);
})->with([
    '$1' => [100, 34],
    '$25' => [2_500, 106],
    '$50' => [5_000, 181],
    '$100' => [10_000, 330],
    '$250' => [25_000, 778],
    '$1,000' => [100_000, 3_018],
    '$999,999.99' => [99_999_999, 2_986_643],
]);

it('adds nothing where there is nothing to cover', function (FeeSchedule $schedule, int $giftCents) {
    expect($schedule->toCover($giftCents))->toBe(0);
})->with([
    'no gift' => [new FeeSchedule(290, 30), 0],
    'a negative amount' => [new FeeSchedule(290, 30), -500],
    'no fee' => [new FeeSchedule(0, 0), 5_000],
    'a share of everything' => [new FeeSchedule(10_000, 0), 5_000],
]);

it('names its share as a percentage', function (int $basisPoints, string $label) {
    expect((new FeeSchedule($basisPoints, 30))->percentLabel())->toBe($label);
})->with([
    [290, '2.9%'],
    [220, '2.2%'],
    [300, '3%'],
    [275, '2.75%'],
    [5, '0.05%'],
]);
