<?php

declare(strict_types=1);

use App\Models\ImportRun;
use App\Models\ImportRunRowKey;
use App\Services\Imports\ImportRowKeys;

/*
 * What a run's check remembers of the rows it has passed, so that a later
 * row finds an earlier one without the rows between being read again.
 */

it('finds the first row a key was seen on, among the rows before', function () {
    $run = ImportRun::factory()->create();
    $keys = app(ImportRowKeys::class);

    $keys->remember($run, 2, 'id:C-1', 'email:ada@example.org:adalovelace');
    $keys->remember($run, 5, 'id:C-1', 'id:C-2');

    expect($keys->earlierRow($run, 9, 'id:C-1'))->toBe(2)
        ->and($keys->earlierRow($run, 9, 'id:C-2'))->toBe(5)
        ->and($keys->earlierRow($run, 9, 'id:C-3'))->toBeNull()
        ->and($keys->earlierRow($run, 9))->toBeNull();
});

it('tries a row\'s keys in the order they are given', function () {
    $run = ImportRun::factory()->create();
    $keys = app(ImportRowKeys::class);

    $keys->remember($run, 2, 'email:ada@example.org:adalovelace');
    $keys->remember($run, 3, 'id:C-7');

    expect($keys->earlierRow($run, 9, 'id:C-7', 'email:ada@example.org:adalovelace'))->toBe(3)
        ->and($keys->earlierRow($run, 9, 'email:ada@example.org:adalovelace', 'id:C-7'))->toBe(2)
        ->and($keys->earlierRow($run, 9, 'id:C-8', 'email:ada@example.org:adalovelace'))->toBe(2);
});

it('finds the earlier row of each key that has one, in the order the keys are given', function () {
    $run = ImportRun::factory()->create();
    $keys = app(ImportRowKeys::class);

    $keys->remember($run, 2, 'email:ada@example.org:adalovelace');
    $keys->remember($run, 3, 'id:C-7', 'email:ada@example.org:adalovelace');
    $keys->remember($run, 9, 'postal:97477:adalovelace');

    expect($keys->earlierRows($run, 9, 'id:C-7', 'postal:97477:adalovelace', 'email:ada@example.org:adalovelace'))
        ->toBe(['id:C-7' => 3, 'email:ada@example.org:adalovelace' => 2])
        ->and($keys->earlierRows($run, 3, 'id:C-7', 'email:ada@example.org:adalovelace'))->toBe(['email:ada@example.org:adalovelace' => 2])
        ->and($keys->earlierRows($run, 9))->toBe([]);
});

it('does not take a row for an earlier row of itself', function () {
    $run = ImportRun::factory()->create();
    $keys = app(ImportRowKeys::class);

    $keys->remember($run, 4, 'id:C-1');
    $keys->remember($run, 4, 'id:C-1');

    expect($keys->earlierRow($run, 4, 'id:C-1'))->toBeNull()
        ->and($keys->earlierRow($run, 3, 'id:C-1'))->toBeNull()
        ->and($keys->earlierRow($run, 5, 'id:C-1'))->toBe(4)
        ->and(ImportRunRowKey::query()->count())->toBe(1);
});

it('tells keys apart by every character, however long they are', function () {
    $run = ImportRun::factory()->create();
    $keys = app(ImportRowKeys::class);
    $long = 'name:'.str_repeat('a', 400);

    $keys->remember($run, 2, 'id:c-1', $long);

    expect($keys->earlierRow($run, 9, 'id:C-1'))->toBeNull()
        ->and($keys->earlierRow($run, 9, $long.'a'))->toBeNull()
        ->and($keys->earlierRow($run, 9, $long))->toBe(2);
});

it('keeps each run\'s keys apart, and drops one run\'s without another\'s', function () {
    [$first, $second] = [ImportRun::factory()->create(), ImportRun::factory()->create()];
    $keys = app(ImportRowKeys::class);

    $keys->remember($first, 2, 'id:C-1');
    $keys->remember($second, 7, 'id:C-1');

    expect($keys->earlierRow($first, 9, 'id:C-1'))->toBe(2)
        ->and($keys->earlierRow($second, 9, 'id:C-1'))->toBe(7);

    $keys->forget($first);

    expect($keys->earlierRow($first, 9, 'id:C-1'))->toBeNull()
        ->and($keys->earlierRow($second, 9, 'id:C-1'))->toBe(7);
});
