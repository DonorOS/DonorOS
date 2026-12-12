<?php

declare(strict_types=1);

use App\Services\Gifts\SplitAllocationService;

it('splits an amount in proportion to the weights', function (int $totalCents, array $weights, array $expected) {
    $parts = (new SplitAllocationService)->allocate($totalCents, $weights);

    expect($parts)->toBe($expected);
})->with([
    'an even split' => [9_000, [1, 1, 1], [3_000, 3_000, 3_000]],
    'one spare cent goes to the earliest of equal weights' => [10_000, [1, 1, 1], [3_334, 3_333, 3_333]],
    'two spare cents go to the two earliest' => [200, [1, 1, 1], [67, 67, 66]],
    'a spare cent goes to the part that lost the largest fraction' => [100, [1, 2], [33, 67]],
    'weights given as amounts' => [5_000, [60_000, 40_000], [3_000, 2_000]],
    'a zero weight receives nothing' => [5_000, [0, 7], [0, 5_000]],
    'fewer cents than parts' => [2, [1, 1, 1], [1, 1, 0]],
    'nothing to allocate' => [0, [3, 1], [0, 0]],
    'amounts whose product exceeds a 64-bit integer' => [
        4_999_999_999_999_999,
        [3_000_000_000_000_001, 1_999_999_999_999_999],
        [3_000_000_000_000_000, 1_999_999_999_999_999],
    ],
]);

it('never gives a part more than its weight when the amount is within the weights', function () {
    $parts = (new SplitAllocationService)->allocate(100, [1, 99, 50]);

    expect($parts)->toBe([1, 66, 33]);
});

it('refuses what it cannot allocate', function (int $totalCents, array $weights, string $message) {
    $allocate = fn () => (new SplitAllocationService)->allocate($totalCents, $weights);

    expect($allocate)->toThrow(InvalidArgumentException::class, $message);
})->with([
    'a negative amount' => [-1, [1, 1], 'The amount to allocate cannot be negative.'],
    'a negative weight' => [100, [2, -1], 'A weight cannot be negative.'],
    'weights that are all zero' => [100, [0, 0], 'At least one weight must be greater than zero.'],
    'no weights' => [100, [], 'At least one weight must be greater than zero.'],
]);
