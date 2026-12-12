<?php

declare(strict_types=1);

use App\Enums\HouseholdRole;
use App\Models\Constituent;
use App\Models\Household;
use App\Services\Households\HouseholdNamingService;
use Illuminate\Database\Eloquent\Collection;

/**
 * An unsaved household member for the naming rules to read.
 *
 * @param  array<string, mixed>  $attributes
 */
function householdMember(HouseholdRole $role, string $firstName, string $lastName, array $attributes = []): Constituent
{
    return Constituent::factory()->make([
        'household_id' => null,
        'household_role' => $role,
        'first_name' => $firstName,
        'last_name' => $lastName,
        ...$attributes,
    ]);
}

it('names a household after its adults', function (Closure $members, string $name, string $formal, string $informal) {
    $names = app(HouseholdNamingService::class)->generate(new Collection($members()));

    expect($names)->toBe([
        'name' => $name,
        'formal_salutation' => $formal,
        'informal_salutation' => $informal,
    ]);
})->with([
    'one person' => [
        fn () => [householdMember(HouseholdRole::Primary, 'Elena', 'Morales')],
        'Morales Household', 'Elena Morales', 'Elena',
    ],
    'a couple who share a last name' => [
        fn () => [
            householdMember(HouseholdRole::Primary, 'Elena', 'Morales'),
            householdMember(HouseholdRole::Spouse, 'David', 'Morales'),
        ],
        'Morales Household', 'Elena and David Morales', 'Elena & David',
    ],
    'a couple with different last names' => [
        fn () => [
            householdMember(HouseholdRole::Primary, 'Elena', 'Morales'),
            householdMember(HouseholdRole::Spouse, 'David', 'Chen'),
        ],
        'Morales & Chen Household', 'Elena Morales and David Chen', 'Elena & David',
    ],
    'a couple with titles' => [
        fn () => [
            householdMember(HouseholdRole::Primary, 'Elena', 'Morales', ['prefix' => 'Dr.']),
            householdMember(HouseholdRole::Spouse, 'David', 'Morales', ['prefix' => 'Mr.']),
        ],
        'Morales Household', 'Dr. Elena Morales and Mr. David Morales', 'Elena & David',
    ],
    'preferred names in the informal salutation' => [
        fn () => [
            householdMember(HouseholdRole::Primary, 'Elena', 'Morales', ['preferred_name' => 'Lena']),
            householdMember(HouseholdRole::Spouse, 'David', 'Morales', ['preferred_name' => 'Dave']),
        ],
        'Morales Household', 'Elena and David Morales', 'Lena & Dave',
    ],
    'the primary member first, whoever was added first' => [
        fn () => [
            householdMember(HouseholdRole::Spouse, 'David', 'Morales'),
            householdMember(HouseholdRole::Primary, 'Elena', 'Morales'),
        ],
        'Morales Household', 'Elena and David Morales', 'Elena & David',
    ],
    'children are not addressed' => [
        fn () => [
            householdMember(HouseholdRole::Primary, 'Elena', 'Morales'),
            householdMember(HouseholdRole::Spouse, 'David', 'Morales'),
            householdMember(HouseholdRole::Child, 'Mateo', 'Morales'),
        ],
        'Morales Household', 'Elena and David Morales', 'Elena & David',
    ],
    'a deceased spouse is not addressed' => [
        fn () => [
            householdMember(HouseholdRole::Primary, 'Elena', 'Morales'),
            householdMember(HouseholdRole::Spouse, 'David', 'Morales', ['is_deceased' => true]),
        ],
        'Morales Household', 'Elena Morales', 'Elena',
    ],
    'an archived member is not addressed' => [
        fn () => [
            householdMember(HouseholdRole::Primary, 'Elena', 'Morales'),
            householdMember(HouseholdRole::Spouse, 'David', 'Chen', ['archived_at' => now()]),
        ],
        'Morales Household', 'Elena Morales', 'Elena',
    ],
    'a household of one deceased person keeps their name' => [
        fn () => [householdMember(HouseholdRole::Primary, 'Elena', 'Morales', ['is_deceased' => true])],
        'Morales Household', 'Elena Morales', 'Elena',
    ],
]);

it('regenerates the stored names from the current members', function () {
    $household = Household::factory()->create(['name' => 'Out of date', 'formal_salutation' => 'Out of date', 'informal_salutation' => 'Out of date']);
    Constituent::factory()->inHousehold($household, HouseholdRole::Primary)->create(['first_name' => 'Elena', 'last_name' => 'Morales']);
    Constituent::factory()->inHousehold($household, HouseholdRole::Spouse)->create(['first_name' => 'David', 'last_name' => 'Morales']);

    app(HouseholdNamingService::class)->refresh($household);

    $this->assertDatabaseHas('households', [
        'id' => $household->id,
        'name' => 'Morales Household',
        'formal_salutation' => 'Elena and David Morales',
        'informal_salutation' => 'Elena & David',
    ]);
});

it('leaves names that were written by hand alone', function () {
    $household = Household::factory()->customNaming()->create([
        'name' => 'The Morales Family',
        'formal_salutation' => 'Dr. and Mr. Morales',
        'informal_salutation' => 'Lena and Dave',
    ]);
    Constituent::factory()->inHousehold($household, HouseholdRole::Primary)->create(['first_name' => 'Elena', 'last_name' => 'Morales']);

    app(HouseholdNamingService::class)->refresh($household);

    $this->assertDatabaseHas('households', [
        'id' => $household->id,
        'name' => 'The Morales Family',
        'formal_salutation' => 'Dr. and Mr. Morales',
        'informal_salutation' => 'Lena and Dave',
    ]);
});
