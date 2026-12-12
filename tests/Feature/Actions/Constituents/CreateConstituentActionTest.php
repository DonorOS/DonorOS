<?php

declare(strict_types=1);

use App\Actions\Constituents\CreateConstituentAction;
use App\Actions\Constituents\Data\ConstituentData;
use App\Enums\ConstituentType;
use App\Enums\HouseholdRole;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;

it('creates an individual with a household of their own', function () {
    $elena = app(CreateConstituentAction::class)->handle(ConstituentData::individual('Elena', 'Morales'));

    expect($elena->type)->toBe(ConstituentType::Individual)
        ->and($elena->household_role)->toBe(HouseholdRole::Primary)
        ->and($elena->display_name)->toBe('Elena Morales')
        ->and($elena->sort_name)->toBe('Morales, Elena');
    $this->assertDatabaseHas('households', [
        'id' => $elena->household_id,
        'name' => 'Morales Household',
        'formal_salutation' => 'Elena Morales',
        'informal_salutation' => 'Elena',
    ]);
});

it('adds an individual to an existing household and renames it', function () {
    $elena = Constituent::factory()->create(['first_name' => 'Elena', 'last_name' => 'Morales']);

    $david = app(CreateConstituentAction::class)->handle(
        ConstituentData::individual('David', 'Morales', $elena->household, HouseholdRole::Spouse),
    );

    expect($david->household_id)->toBe($elena->household_id)
        ->and($david->household_role)->toBe(HouseholdRole::Spouse);
    $this->assertDatabaseCount('households', 1);
    $this->assertDatabaseHas('households', [
        'id' => $elena->household_id,
        'name' => 'Morales Household',
        'formal_salutation' => 'Elena and David Morales',
        'informal_salutation' => 'Elena & David',
    ]);
});

it('gives someone who joins a household no special role unless one is stated', function () {
    $elena = Constituent::factory()->create();

    $relative = app(CreateConstituentAction::class)->handle(
        ConstituentData::individual('Rosa', 'Morales', $elena->household),
    );

    expect($relative->household_role)->toBe(HouseholdRole::Other);
});

it('refuses a second primary member and creates nothing', function () {
    $elena = Constituent::factory()->create();

    $create = fn () => app(CreateConstituentAction::class)->handle(
        ConstituentData::individual('David', 'Morales', $elena->household, HouseholdRole::Primary),
    );

    expect($create)->toThrow(InvariantViolationException::class, 'The household already has a primary member.');
    $this->assertDatabaseCount('constituents', 1);
});

it('refuses an individual it cannot create', function (ConstituentData $data, string $message) {
    $create = fn () => app(CreateConstituentAction::class)->handle($data);

    expect($create)->toThrow(InvariantViolationException::class, $message);
    $this->assertDatabaseCount('constituents', 0);
    $this->assertDatabaseCount('households', 0);
})->with([
    'no name' => [fn () => ConstituentData::individual(), 'An individual needs a first name or a last name.'],
    'a blank name' => [fn () => ConstituentData::individual('', '  '), 'An individual needs a first name or a last name.'],
    'a new household whose first member is not primary' => [
        fn () => ConstituentData::individual('David', 'Morales', householdRole: HouseholdRole::Spouse),
        'The first member of a household is its primary member.',
    ],
    'an organization with no name' => [fn () => ConstituentData::organization(''), 'An organization needs a name.'],
]);

it('creates an organization without a household', function () {
    $organization = app(CreateConstituentAction::class)->handle(ConstituentData::organization('Northfield Manufacturing'));

    expect($organization->type)->toBe(ConstituentType::Organization)
        ->and($organization->household_id)->toBeNull()
        ->and($organization->household_role)->toBeNull()
        ->and($organization->display_name)->toBe('Northfield Manufacturing')
        ->and($organization->sort_name)->toBe('Northfield Manufacturing');
    $this->assertDatabaseCount('households', 0);
});

it('stores the name parts, contact preferences, and custom fields it is given', function () {
    $samuel = app(CreateConstituentAction::class)->handle(ConstituentData::individual(
        'Samuel',
        'Okafor',
        prefix: 'Dr.',
        middleName: 'Chidi',
        suffix: 'Jr.',
        preferredName: 'Sam',
        doNotMail: true,
        anonymousDonor: true,
        customFields: ['volunteer' => true],
    ));

    $this->assertDatabaseHas('constituents', [
        'id' => $samuel->id,
        'prefix' => 'Dr.',
        'middle_name' => 'Chidi',
        'suffix' => 'Jr.',
        'preferred_name' => 'Sam',
        'display_name' => 'Samuel Okafor Jr.',
        'sort_name' => 'Okafor, Samuel',
        'do_not_mail' => true,
        'do_not_email' => false,
        'anonymous_donor' => true,
    ]);
    expect($samuel->refresh()->custom_fields)->toBe(['volunteer' => true]);
    $this->assertDatabaseHas('households', [
        'id' => $samuel->household_id,
        'formal_salutation' => 'Dr. Samuel Okafor Jr.',
        'informal_salutation' => 'Sam',
    ]);
});
