<?php

declare(strict_types=1);

use App\Services\Money\MoneyService;

it('reads a typed amount as integer cents', function (string $typed, int $cents) {
    expect(app(MoneyService::class)->toCents($typed))->toBe($cents);
})->with([
    'whole dollars' => ['250', 25_000],
    'dollars and cents' => ['1250.50', 125_050],
    'one decimal place' => ['19.9', 1_990],
    'thousands separators' => ['1,250,000.07', 125_000_007],
    'a currency symbol and spaces' => [' $ 40.00 ', 4_000],
    'an amount floats cannot hold exactly' => ['0.29', 29],
    'leading zeros' => ['007.05', 705],
    'zero' => ['0', 0],
]);

it('refuses text that is not an amount', function (?string $typed) {
    $money = app(MoneyService::class);

    expect($money->isValid($typed))->toBeFalse()
        ->and(fn () => $money->toCents($typed))->toThrow(InvalidArgumentException::class, 'Enter an amount such as 1,250.00.');
})->with([
    'nothing' => [null],
    'blank' => [''],
    'words' => ['ten dollars'],
    'three decimal places' => ['10.005'],
    'a negative amount' => ['-5.00'],
    'misplaced separators' => ['1,25.00'],
    'scientific notation' => ['1e3'],
    'more digits than an integer of cents can hold' => ['99999999999999.00'],
]);

it('formats cents for display', function (int $cents, string $currency, string $expected) {
    expect(app(MoneyService::class)->format($cents, $currency))->toBe($expected);
})->with([
    'dollars' => [125_050, 'USD', '$1,250.50'],
    'under a dollar' => [5, 'USD', '$0.05'],
    'a reversal' => [-4_000, 'USD', '-$40.00'],
    'millions' => [123_456_789, 'USD', '$1,234,567.89'],
    'another currency' => [10_000, 'EUR', '€100.00'],
]);

it('drops the cents from a headline figure only when there are none', function () {
    $money = app(MoneyService::class);

    expect($money->formatCompact(30_000_000))->toBe('$300,000')
        ->and($money->formatCompact(21_194_925))->toBe('$211,949.25');
});

it('writes cents as a plain decimal for an input or an export', function () {
    $money = app(MoneyService::class);

    expect($money->toDecimal(125_050))->toBe('1250.50')
        ->and($money->toDecimal(-705))->toBe('-7.05')
        ->and($money->toCents($money->toDecimal(125_050)))->toBe(125_050);
});

it('works out a whole percentage, rounded down', function (int $part, int $whole, int $percent) {
    expect(app(MoneyService::class)->percentOf($part, $whole))->toBe($percent);
})->with([
    'part of the way' => [21_194_925, 30_000_000, 70],
    'just short of the whole' => [9_999, 10_000, 99],
    'past the goal' => [15_000, 10_000, 150],
    'nothing raised' => [0, 10_000, 0],
    'no goal' => [5_000, 0, 0],
    'net reversals' => [-500, 10_000, 0],
]);
