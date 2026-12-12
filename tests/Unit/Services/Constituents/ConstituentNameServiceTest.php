<?php

declare(strict_types=1);

use App\Services\Constituents\ConstituentNameService;

it('builds the name shown in the interface', function (?string $firstName, ?string $lastName, ?string $suffix, string $expected) {
    $displayName = (new ConstituentNameService)->displayName($firstName, $lastName, $suffix);

    expect($displayName)->toBe($expected);
})->with([
    'first and last name' => ['Elena', 'Morales', null, 'Elena Morales'],
    'with a suffix' => ['Samuel', 'Okafor', 'Jr.', 'Samuel Okafor Jr.'],
    'last name only' => [null, 'Morales', null, 'Morales'],
    'first name only' => ['Elena', null, null, 'Elena'],
]);

it('builds the name lists are ordered by', function (?string $firstName, ?string $lastName, string $expected) {
    $sortName = (new ConstituentNameService)->sortName($firstName, $lastName);

    expect($sortName)->toBe($expected);
})->with([
    'first and last name' => ['Elena', 'Morales', 'Morales, Elena'],
    'last name only' => [null, 'Morales', 'Morales'],
    'first name only' => ['Elena', null, 'Elena'],
]);
