<?php

declare(strict_types=1);

use App\Services\Receipts\NumberSequenceService;
use Illuminate\Support\Facades\DB;

it('starts at one and counts up without gaps', function () {
    $sequences = app(NumberSequenceService::class);

    $numbers = [$sequences->next('receipt'), $sequences->next('receipt'), $sequences->next('receipt')];

    expect($numbers)->toBe([1, 2, 3]);
});

it('keeps each named sequence separate', function () {
    $sequences = app(NumberSequenceService::class);
    $sequences->next('receipt');
    $sequences->next('receipt');

    $first = $sequences->next('batch');

    expect($first)->toBe(1);
});

it('gives a number back when the work that took it is rolled back', function () {
    $sequences = app(NumberSequenceService::class);
    $sequences->next('receipt');

    try {
        DB::transaction(function () use ($sequences): void {
            $sequences->next('receipt');

            throw new RuntimeException('The receipt could not be saved.');
        });
    } catch (RuntimeException) {
        // The number taken inside the transaction is released with it.
    }

    expect($sequences->next('receipt'))->toBe(2);
});
