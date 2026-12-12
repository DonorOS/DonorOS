<?php

declare(strict_types=1);

use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\Household;
use App\Services\Constituents\ConstituentLookupService;

/**
 * The names a lookup finds, in order.
 *
 * @return list<string>
 */
function lookedUp(string $typed): array
{
    return app(ConstituentLookupService::class)->search($typed)->pluck('name')->all();
}

it('finds a person by the words of their name in any order', function (string $typed) {
    Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    Constituent::factory()->create(['first_name' => 'Grace', 'last_name' => 'Hopper']);

    expect(lookedUp($typed))->toBe(['Ada Lovelace']);
})->with([
    'first then last' => ['ada love'],
    'last then first' => ['Lovelace Ada'],
    'part of one word' => ['ovel'],
]);

it('finds the members of a household by its name', function () {
    $household = Household::factory()->create(['name' => 'The Byron-King Household']);
    Constituent::factory()->inHousehold($household)->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    Constituent::factory()->create(['first_name' => 'Grace', 'last_name' => 'Hopper']);

    expect(lookedUp('byron-king'))->toBe(['Ada Lovelace']);
});

it('finds a person by an email address', function () {
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    EmailAddress::factory()->create(['constituent_id' => $ada->id, 'email' => 'ada@analytical.example']);
    Constituent::factory()->create(['first_name' => 'Grace', 'last_name' => 'Hopper']);

    expect(lookedUp('ada@analytical'))->toBe(['Ada Lovelace']);
});

it('finds an organization by its name', function () {
    Constituent::factory()->organization()->create(['organization_name' => 'Analytical Engine Society']);

    expect(lookedUp('engine society'))->toBe(['Analytical Engine Society']);
});

it('leaves archived constituents out', function () {
    Constituent::factory()->archived()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);

    expect(lookedUp('lovelace'))->toBe([]);
});

it('finds nothing until something is typed', function () {
    Constituent::factory()->create();

    expect(lookedUp('   '))->toBe([]);
});

it('matches a wildcard character as it was typed', function () {
    Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);

    expect(lookedUp('%'))->toBe([]);
});

it('tells two people apart by their household and email address', function () {
    $household = Household::factory()->create(['name' => 'The Lovelace Household']);
    $ada = Constituent::factory()->inHousehold($household)->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    EmailAddress::factory()->create(['constituent_id' => $ada->id, 'email' => 'ada@analytical.example', 'is_primary' => true]);

    $match = app(ConstituentLookupService::class)->search('ada')->sole();

    expect($match->detail)->toBe('The Lovelace Household · ada@analytical.example');
});

it('returns at most the number of matches asked for, by sort name', function () {
    Constituent::factory()->create(['first_name' => 'Cy', 'last_name' => 'Lovelace']);
    Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    Constituent::factory()->create(['first_name' => 'Bea', 'last_name' => 'Lovelace']);

    $names = app(ConstituentLookupService::class)->search('lovelace', limit: 2)->pluck('name')->all();

    expect($names)->toBe(['Ada Lovelace', 'Bea Lovelace']);
});
