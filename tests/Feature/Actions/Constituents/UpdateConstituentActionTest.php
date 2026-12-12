<?php

declare(strict_types=1);

use App\Actions\Constituents\Data\ConstituentData;
use App\Actions\Constituents\UpdateConstituentAction;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;

it('renames a person and regenerates the names shown in lists', function () {
    $person = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Byron']);

    $updated = app(UpdateConstituentAction::class)->handle($person, ConstituentData::individual(
        firstName: 'Ada',
        lastName: 'Lovelace',
        preferredName: 'Addie',
        doNotMail: true,
        isDeceased: true,
    ));

    expect($updated->only(['first_name', 'last_name', 'preferred_name', 'display_name', 'sort_name', 'do_not_mail', 'is_deceased']))->toBe([
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'preferred_name' => 'Addie',
        'display_name' => 'Ada Lovelace',
        'sort_name' => 'Lovelace, Ada',
        'do_not_mail' => true,
        'is_deceased' => true,
    ]);
});

it('renames the household when its only member is renamed', function () {
    $person = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Byron']);

    app(UpdateConstituentAction::class)->handle($person, ConstituentData::individual(firstName: 'Ada', lastName: 'Lovelace'));

    expect($person->household->refresh()->name)->toContain('Lovelace');
});

it('leaves a household that was named by hand alone', function () {
    $person = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Byron']);
    $person->household->update(['name' => 'The Byron Family', 'has_custom_naming' => true]);

    app(UpdateConstituentAction::class)->handle($person, ConstituentData::individual(firstName: 'Ada', lastName: 'Lovelace'));

    expect($person->household->refresh()->name)->toBe('The Byron Family');
});

it('keeps a person in their household', function () {
    [$primary, $spouse] = couple();

    $updated = app(UpdateConstituentAction::class)->handle($spouse, ConstituentData::individual(firstName: 'Renee', lastName: 'Haddad'));

    expect($updated->household_id)->toBe($primary->household_id)
        ->and($updated->household_role)->toBe($spouse->household_role);
});

it('renames an organization', function () {
    $organization = Constituent::factory()->organization()->create();

    $updated = app(UpdateConstituentAction::class)->handle($organization, ConstituentData::organization('Summit Path Credit Union', doNotEmail: true));

    expect($updated->only(['organization_name', 'display_name', 'sort_name', 'do_not_email', 'household_id']))->toBe([
        'organization_name' => 'Summit Path Credit Union',
        'display_name' => 'Summit Path Credit Union',
        'sort_name' => 'Summit Path Credit Union',
        'do_not_email' => true,
        'household_id' => null,
    ]);
});

it('refuses a change that breaks a rule', function (Closure $constituent, Closure $data, string $message) {
    expect(fn () => app(UpdateConstituentAction::class)->handle($constituent(), $data()))
        ->toThrow(InvariantViolationException::class, $message);
})->with([
    'a person with no name' => [
        fn () => Constituent::factory()->create(),
        fn () => ConstituentData::individual(),
        'An individual needs a first name or a last name.',
    ],
    'an organization with no name' => [
        fn () => Constituent::factory()->organization()->create(),
        fn () => ConstituentData::organization('  '),
        'An organization needs a name.',
    ],
    'a person becoming an organization' => [
        fn () => Constituent::factory()->create(),
        fn () => ConstituentData::organization('Lovelace Ltd'),
        'An individual cannot become an organization, or an organization an individual.',
    ],
]);
