<?php

declare(strict_types=1);

use App\Enums\MatchKeyKind;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\PhoneNumber;
use App\Services\Constituents\MatchKeyService;

/*
 * What a name, a postal code, a phone number, and a street address come to
 * when two records are compared, and the keys a constituent has for them.
 */

/**
 * @return list<string>
 */
function keysFor(Constituent $constituent): array
{
    return collect(app(MatchKeyService::class)->keysFor($constituent->fresh()))
        ->map(fn (array $key): string => "{$key['kind']->value}: {$key['key']}")
        ->sort()
        ->values()
        ->all();
}

it('compares a name by its letters and digits', function (array $parts, string $key) {
    expect(app(MatchKeyService::class)->nameKey(...$parts))->toBe($key);
})->with([
    'capitals and spacing' => [['  Mary ', 'SMITH'], 'marysmith'],
    'punctuation' => [['Mary-Anne', "O'Neil"], 'maryanneoneil'],
    'a part that is missing' => [[null, 'Smith'], 'smith'],
    'an accent, which is kept' => [['José', 'Núñez'], 'josénúñez'],
    'an organization' => [["St. Mark's Food Bank, Inc."], 'stmarksfoodbankinc'],
    'nothing' => [[null, null], ''],
]);

it('compares a postal code by its first five letters and digits', function (?string $postalCode, ?string $key) {
    expect(app(MatchKeyService::class)->postalKey($postalCode))->toBe($key);
})->with([
    'five digits' => ['97477', '97477'],
    'nine digits' => ['97477-1234', '97477'],
    'letters and a space' => ['K1A 0B1', 'k1a0b'],
    'blank' => ['  ', null],
    'none' => [null, null],
]);

it('compares a phone number by its digits', function (?string $number, ?string $key) {
    expect(app(MatchKeyService::class)->phoneKey($number))->toBe($key);
})->with([
    'punctuation' => ['(541) 555-0101', '5415550101'],
    'a country code written with a plus' => ['+1 541 555 0101', '5415550101'],
    'a leading one' => ['1-541-555-0101', '5415550101'],
    'an extension' => ['541.555.0101 x12', '5415550101'],
    'an extension spelled out' => ['541-555-0101 ext. 4', '5415550101'],
    'seven digits' => ['555-0142', '5550142'],
    'another country' => ['+44 20 7946 0958', '442079460958'],
    'too few digits to compare' => ['0142', null],
    'none' => [null, null],
]);

it('compares a street address without its unit, with street types and directions written one way', function (?string $line, ?string $key) {
    expect(app(MatchKeyService::class)->streetKey($line))->toBe($key);
})->with([
    'spelled out' => ['123 North Main Street', '123 n main st'],
    'abbreviated' => ['123 N. Main St.', '123 n main st'],
    'an apartment' => ['123 N Main St, Apt 4B', '123 n main st'],
    'a unit number' => ['123 N Main St #4', '123 n main st'],
    'a suite' => ['123 n main st Suite 200', '123 n main st'],
    'an avenue' => ['45 Oak Avenue', '45 oak ave'],
    'an apostrophe' => ["9 O'Brien Court", '9 obrien ct'],
    'an accent' => ['12 Rue de l\'Église', '12 rue de leglise'],
    'a post office box' => ['P.O. Box 12', 'po box 12'],
    'a post office box spelled out' => ['Post Office Box 12', 'po box 12'],
    'blank' => [' ', null],
    'none' => [null, null],
]);

it('compares how a name sounds, for names spelled differently', function () {
    $keys = app(MatchKeyService::class);

    expect($keys->phoneticKey('Katherine', 'Smyth', '97477'))->toBe('S530|k|97477')
        ->and($keys->phoneticKey('Kathy', 'Smith', '97477-0001'))->toBe('S530|k|97477')
        ->and($keys->phoneticKey('Jon', 'Jonson', '04101'))->toBe($keys->phoneticKey('John', 'Johnson', '04101'))
        ->and($keys->phoneticKey('Katherine', 'Smyth', '97401'))->not->toBe('S530|k|97477')
        ->and($keys->phoneticKey('Katherine', 'Smyth', null))->toBeNull()
        ->and($keys->phoneticKey(null, 'Smyth', '97477'))->toBeNull()
        ->and($keys->phoneticKey('Katherine', null, '97477'))->toBeNull();
});

it('gives a last name its Soundex code', function (string $lastName, string $code) {
    expect(app(MatchKeyService::class)->phoneticKey('Ada', $lastName, '97477'))->toBe("{$code}|a|97477");
})->with([
    'consonants that sound alike, side by side' => ['Pfister', 'P236'],
    'consonants that sound alike, either side of an H' => ['Ashcraft', 'A261'],
    'consonants that sound alike, either side of a vowel' => ['Tymczak', 'T522'],
    'a name that begins with an H' => ['Honeyman', 'H555'],
    'a long name, cut after three digits' => ['Washington', 'W252'],
    'a short name, filled with zeros' => ['Lee', 'L000'],
    'a doubled letter' => ['Gutierrez', 'G362'],
    'a single letter' => ['O', 'O000'],
    'lower case' => ['jackson', 'J250'],
    'an accent' => ['Muñoz', 'M520'],
    'an apostrophe' => ["O'Brien", 'O165'],
    'a hyphen' => ['Smith-Jones', 'S532'],
]);

it('keeps the first letter of a last name, so that names which only end alike stay apart', function () {
    $keys = app(MatchKeyService::class);

    expect($keys->phoneticKey('Miriam', 'Farouk', '97477'))->toBe('F620|m|97477')
        ->and($keys->phoneticKey('Mateo', 'Varga', '97477'))->toBe('V620|m|97477')
        ->and($keys->phoneticKey('Dana', 'Kaplan', '97477'))->not->toBe($keys->phoneticKey('Dana', 'Caplan', '97477'));
});

it('has no key for a last name without a letter', function () {
    expect(app(MatchKeyService::class)->phoneticKey('Ada', '4711', '97477'))->toBeNull();
});

it('gives a person a key for each email address, phone number, and address, alone and with the name', function () {
    $person = Constituent::factory()->create(['first_name' => 'Elena', 'last_name' => 'Morales']);
    EmailAddress::factory()->primary()->create(['constituent_id' => $person->id, 'email' => 'elena@example.org']);
    EmailAddress::factory()->create(['constituent_id' => $person->id, 'email' => 'em@work.example']);
    PhoneNumber::factory()->create(['constituent_id' => $person->id, 'number' => '(541) 555-0101']);
    Address::factory()->ownedBy($person)->create(['line1' => '12 North Mill Street, Apt 2', 'postal_code' => '97477-1234']);

    expect(keysFor($person))->toBe([
        'email: elena@example.org',
        'email: em@work.example',
        'email_name: elenamorales|elena@example.org',
        'email_name: elenamorales|em@work.example',
        'name_postal: elenamorales|97477',
        'name_street: elenamorales|12 n mill st',
        'phone: 5415550101',
        'phone_name: elenamorales|5415550101',
        'phonetic: M642|e|97477',
    ]);
});

it('counts a household\'s address as each member\'s', function () {
    [$primary, $spouse] = couple();
    $primary->update(['first_name' => 'Elena', 'last_name' => 'Morales']);
    $spouse->update(['first_name' => 'Marco', 'last_name' => 'Morales']);
    Address::factory()->create(['household_id' => $primary->household_id, 'line1' => '12 Mill St', 'postal_code' => '97477']);

    expect(keysFor($primary))->toBe(['name_postal: elenamorales|97477', 'name_street: elenamorales|12 mill st', 'phonetic: M642|e|97477'])
        ->and(keysFor($spouse))->toBe(['name_postal: marcomorales|97477', 'name_street: marcomorales|12 mill st', 'phonetic: M642|m|97477']);
});

it('gives an organization keys by its name, and none by how a name sounds', function () {
    $organization = Constituent::factory()->organization()->create(['organization_name' => 'Riverbend Hardware, LLC']);
    EmailAddress::factory()->create(['constituent_id' => $organization->id, 'email' => 'office@riverbend.example']);
    Address::factory()->ownedBy($organization)->create(['line1' => '1 Foundry Road', 'postal_code' => '97401']);

    expect(keysFor($organization))->toBe([
        'email: office@riverbend.example',
        'email_name: riverbendhardwarellc|office@riverbend.example',
        'name_postal: riverbendhardwarellc|97401',
        'name_street: riverbendhardwarellc|1 foundry rd',
    ]);
});

it('gives no key to a constituent with a name and nothing else', function () {
    expect(keysFor(Constituent::factory()->create()))->toBe([]);
});

it('keeps a key that is longer than its column as a hash', function () {
    $person = Constituent::factory()->create(['first_name' => 'Elena', 'last_name' => 'Morales']);
    $email = str_repeat('a', 180).'@example.org';
    EmailAddress::factory()->create(['constituent_id' => $person->id, 'email' => $email]);

    app(MatchKeyService::class)->refresh($person);

    expect(matchKeysOf($person))->toBe([
        'email: sha256:'.hash('sha256', $email),
        'email_name: sha256:'.hash('sha256', "elenamorales|{$email}"),
    ]);
});

it('stores what changed and leaves the rest', function () {
    $person = Constituent::factory()->create(['first_name' => 'Elena', 'last_name' => 'Morales']);
    $email = EmailAddress::factory()->create(['constituent_id' => $person->id, 'email' => 'elena@example.org']);
    $keys = app(MatchKeyService::class);

    $keys->refresh($person);
    $kept = $person->matchKeys()->where('kind', MatchKeyKind::Email)->sole()->id;

    PhoneNumber::factory()->create(['constituent_id' => $person->id, 'number' => '555-0142']);
    $keys->refresh($person);

    expect(matchKeysOf($person))->toBe(['email: elena@example.org', 'email_name: elenamorales|elena@example.org', 'phone: 5550142', 'phone_name: elenamorales|5550142'])
        ->and($person->matchKeys()->where('kind', MatchKeyKind::Email)->sole()->id)->toBe($kept);

    $email->delete();
    $keys->refresh($person);

    expect(matchKeysOf($person))->toBe(['phone: 5550142', 'phone_name: elenamorales|5550142']);
});
