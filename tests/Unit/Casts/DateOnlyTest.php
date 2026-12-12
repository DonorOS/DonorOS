<?php

declare(strict_types=1);

use App\Casts\DateOnly;
use App\Models\Gift;
use Carbon\CarbonImmutable;

it('stores a date without a time', function (DateTimeInterface|string $value) {
    $stored = (new DateOnly)->set(new Gift, 'gift_date', $value, []);

    expect($stored)->toBe('2026-03-15');
})->with([
    'a date string' => ['2026-03-15'],
    'a timestamp string' => ['2026-03-15 23:59:59'],
    'a date object' => [new DateTimeImmutable('2026-03-15 18:30:00')],
]);

it('reads a stored date as midnight on that day', function (string $stored) {
    $date = (new DateOnly)->get(new Gift, 'gift_date', $stored, []);

    expect($date)->toBeInstanceOf(CarbonImmutable::class)
        ->and($date->format('Y-m-d H:i:s'))->toBe('2026-03-15 00:00:00');
})->with([
    'a date' => ['2026-03-15'],
    'a value that carries a time' => ['2026-03-15 18:30:00'],
]);

it('keeps an empty date empty', function () {
    $cast = new DateOnly;

    expect($cast->get(new Gift, 'check_date', null, []))->toBeNull()
        ->and($cast->set(new Gift, 'check_date', null, []))->toBeNull();
});
