<?php

declare(strict_types=1);

use App\Actions\Addresses\Data\AddressData;
use App\Actions\Addresses\ManageAddressesAction;
use App\Enums\AddressType;
use App\Exceptions\InvariantViolationException;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\Household;

/**
 * The addresses of an owner as street => primary, oldest first.
 *
 * @return array<string, bool>
 */
function primaryByStreet(Household|Constituent $owner): array
{
    return $owner->addresses()->orderBy('id')->pluck('is_primary', 'line1')->all();
}

it('makes the first address of an owner its primary address', function (Closure $owner, array $ownedBy) {
    $owner = $owner();

    $address = app(ManageAddressesAction::class)->add(
        $owner,
        new AddressData('12 Analytical Way', 'Unit 3', 'Portland', 'OR', '97205'),
    );

    expect($address->refresh()->only(['line1', 'line2', 'city', 'region', 'postal_code', 'country', 'type', 'is_primary']))->toBe([
        'line1' => '12 Analytical Way',
        'line2' => 'Unit 3',
        'city' => 'Portland',
        'region' => 'OR',
        'postal_code' => '97205',
        'country' => 'US',
        'type' => AddressType::Home,
        'is_primary' => true,
    ])
        ->and([$address->household_id !== null, $address->constituent_id !== null])->toBe($ownedBy)
        ->and($owner->addresses()->sole()->is($address))->toBeTrue();
})->with([
    'a household' => [fn () => Household::factory()->create(), [true, false]],
    'an organization' => [fn () => Constituent::factory()->organization()->create(), [false, true]],
    'one person' => [fn () => Constituent::factory()->create(), [false, true]],
]);

it('keeps the primary address when another is added', function () {
    $household = Household::factory()->create();
    $addresses = app(ManageAddressesAction::class);
    $addresses->add($household, new AddressData('12 Analytical Way'));

    $cabin = $addresses->add($household, new AddressData('8 Lake Road', type: AddressType::Seasonal));

    expect(primaryByStreet($household))->toBe(['12 Analytical Way' => true, '8 Lake Road' => false])
        ->and($cabin->type)->toBe(AddressType::Seasonal);
});

it('adds an address as the primary one when asked', function () {
    $household = Household::factory()->create();
    $addresses = app(ManageAddressesAction::class);
    $addresses->add($household, new AddressData('12 Analytical Way'));

    $addresses->add($household, new AddressData('8 Lake Road'), makePrimary: true);

    expect(primaryByStreet($household))->toBe(['12 Analytical Way' => false, '8 Lake Road' => true]);
});

it('gives a household and one of its members a primary address each', function () {
    $ada = Constituent::factory()->create();
    $addresses = app(ManageAddressesAction::class);

    $addresses->add($ada->household, new AddressData('12 Analytical Way'));
    $addresses->add($ada, new AddressData('1 Office Park'));

    expect(primaryByStreet($ada->household))->toBe(['12 Analytical Way' => true])
        ->and(primaryByStreet($ada))->toBe(['1 Office Park' => true]);
});

it('tidies an address before it is stored', function () {
    $address = app(ManageAddressesAction::class)->add(
        Household::factory()->create(),
        new AddressData('  12 Analytical Way ', '   ', ' Portland ', '', ' 97205 ', ' ca '),
    );

    expect($address->refresh()->only(['line1', 'line2', 'city', 'region', 'postal_code', 'country']))->toBe([
        'line1' => '12 Analytical Way',
        'line2' => null,
        'city' => 'Portland',
        'region' => null,
        'postal_code' => '97205',
        'country' => 'CA',
    ]);
});

it('stores values as long as the columns allow', function () {
    $address = app(ManageAddressesAction::class)->add(
        Household::factory()->create(),
        new AddressData(str_repeat('a', 255), str_repeat('b', 255), str_repeat('c', 120), str_repeat('d', 64), str_repeat('9', 20)),
    );

    expect(array_map(mb_strlen(...), $address->refresh()->only(['line1', 'line2', 'city', 'region', 'postal_code'])))->toBe([
        'line1' => 255,
        'line2' => 255,
        'city' => 120,
        'region' => 64,
        'postal_code' => 20,
    ]);
});

it('refuses an address that breaks a rule', function (AddressData $data, string $message) {
    $household = Household::factory()->create();

    $add = fn () => app(ManageAddressesAction::class)->add($household, $data);

    expect($add)->toThrow(InvariantViolationException::class, $message);
    $this->assertDatabaseCount('addresses', 0);
})->with([
    'no street address' => [new AddressData(null, city: 'Portland'), 'An address needs a street address.'],
    'a blank street address' => [new AddressData('   '), 'An address needs a street address.'],
    'a street address that is too long' => [new AddressData(str_repeat('a', 256)), 'The street address can be at most 255 characters.'],
    'a second line that is too long' => [new AddressData('12 Analytical Way', str_repeat('b', 256)), 'The second address line can be at most 255 characters.'],
    'a city that is too long' => [new AddressData('12 Analytical Way', city: str_repeat('c', 121)), 'The city can be at most 120 characters.'],
    'a state that is too long' => [new AddressData('12 Analytical Way', region: str_repeat('d', 65)), 'The state or province can be at most 64 characters.'],
    'a postal code that is too long' => [new AddressData('12 Analytical Way', postalCode: str_repeat('9', 21)), 'The postal code can be at most 20 characters.'],
    'a country name' => [new AddressData('12 Analytical Way', country: 'Canada'), 'The country is a two-letter code'],
    'a three-letter country code' => [new AddressData('12 Analytical Way', country: 'USA'), 'The country is a two-letter code'],
    'a country code with a digit' => [new AddressData('12 Analytical Way', country: 'U1'), 'The country is a two-letter code'],
    'no country' => [new AddressData('12 Analytical Way', country: ''), 'The country is a two-letter code'],
]);

it('changes what an address says, and not its owner or whether it is primary', function () {
    $household = Household::factory()->create();
    $address = Address::factory()->primary()->create(['household_id' => $household->id, 'line1' => '12 Analytical Way']);

    app(ManageAddressesAction::class)->update(
        $address,
        new AddressData('14 Analytical Way', 'Suite 2', 'Salem', 'OR', '97301', 'us', AddressType::Work),
    );

    expect($address->refresh()->only(['household_id', 'constituent_id', 'type', 'line1', 'line2', 'city', 'region', 'postal_code', 'country', 'is_primary']))->toBe([
        'household_id' => $household->id,
        'constituent_id' => null,
        'type' => AddressType::Work,
        'line1' => '14 Analytical Way',
        'line2' => 'Suite 2',
        'city' => 'Salem',
        'region' => 'OR',
        'postal_code' => '97301',
        'country' => 'US',
        'is_primary' => true,
    ]);
});

it('keeps an address as it was when a change breaks a rule', function () {
    $address = Address::factory()->create(['line1' => '12 Analytical Way']);

    $update = fn () => app(ManageAddressesAction::class)->update($address, new AddressData('', city: 'Salem'));

    expect($update)->toThrow(InvariantViolationException::class, 'An address needs a street address.')
        ->and($address->refresh()->line1)->toBe('12 Analytical Way');
});

it('makes another address the primary one of its owner alone', function () {
    $household = Household::factory()->create();
    Address::factory()->primary()->create(['household_id' => $household->id, 'line1' => '12 Analytical Way']);
    $cabin = Address::factory()->create(['household_id' => $household->id, 'line1' => '8 Lake Road']);
    $neighbor = Address::factory()->primary()->create(['line1' => '99 Elsewhere Road']);

    $cabin = app(ManageAddressesAction::class)->makePrimary($cabin);

    expect($cabin->is_primary)->toBeTrue()
        ->and(primaryByStreet($household))->toBe(['12 Analytical Way' => false, '8 Lake Road' => true])
        ->and($neighbor->refresh()->is_primary)->toBeTrue();
});

it('leaves the primary address alone when it is made primary again', function () {
    $household = Household::factory()->create();
    $home = Address::factory()->primary()->create(['household_id' => $household->id, 'line1' => '12 Analytical Way']);
    Address::factory()->create(['household_id' => $household->id, 'line1' => '8 Lake Road']);

    app(ManageAddressesAction::class)->makePrimary($home);

    expect(primaryByStreet($household))->toBe(['12 Analytical Way' => true, '8 Lake Road' => false]);
});

it('removes an address and keeps a primary address among those that remain', function (string $removed, array $remaining) {
    $household = Household::factory()->create();
    Address::factory()->primary()->create(['household_id' => $household->id, 'line1' => '12 Analytical Way']);
    Address::factory()->create(['household_id' => $household->id, 'line1' => '8 Lake Road']);
    Address::factory()->create(['household_id' => $household->id, 'line1' => '1 Office Park']);

    app(ManageAddressesAction::class)->remove($household->addresses()->where('line1', $removed)->sole());

    expect(primaryByStreet($household))->toBe($remaining);
})->with([
    'the primary address, which the oldest one replaces' => ['12 Analytical Way', ['8 Lake Road' => true, '1 Office Park' => false]],
    'another address' => ['8 Lake Road', ['12 Analytical Way' => true, '1 Office Park' => false]],
]);

it('removes the only address', function () {
    $address = Address::factory()->primary()->create();

    app(ManageAddressesAction::class)->remove($address);

    $this->assertDatabaseCount('addresses', 0);
});
