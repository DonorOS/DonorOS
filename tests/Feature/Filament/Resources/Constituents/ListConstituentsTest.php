<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\AddressType;
use App\Enums\ConstituentType;
use App\Enums\HouseholdRole;
use App\Enums\ReversalReason;
use App\Enums\SoftCreditType;
use App\Filament\Resources\Constituents\ConstituentResource;
use App\Filament\Resources\Constituents\Pages\ListConstituents;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\Household;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * The People & Households list, opened by a signed-in member of staff.
 */
function listConstituents(): Testable
{
    return Livewire::actingAs(User::factory()->create())->test(ListConstituents::class);
}

it('lists constituents with their lifetime hard credit and last gift', function () {
    $donor = Constituent::factory()->create();
    $employer = Constituent::factory()->organization()->create();
    $nonDonor = Constituent::factory()->create();
    recordGift($donor, 10_000, giftDate: '2025-04-01');
    recordGift($donor, 25_050, giftDate: '2026-09-15');
    recordGift($donor, 99_900, giftDate: '2026-10-01', asDraft: true);
    recordGift($employer, 40_000, giftDate: '2026-02-01', softCredits: [new SoftCreditData($donor, SoftCreditType::EmployerMatch)]);
    app(ReverseGiftAction::class)->handle(recordGift($donor, 5_000, giftDate: '2026-11-01'), ReversalReason::Refund, reversedOn: '2026-11-02');

    listConstituents()
        ->assertCanSeeTableRecords([$donor, $employer, $nonDonor])
        ->assertTableColumnFormattedStateSet('lifetime_cents', '$350.50', record: $donor)
        ->assertTableColumnFormattedStateSet('last_gift_on', 'Sep 15, 2026', record: $donor)
        ->assertTableColumnFormattedStateSet('lifetime_cents', '$400.00', record: $employer)
        ->assertTableColumnFormattedStateSet('lifetime_cents', '$0.00', record: $nonDonor)
        ->assertTableColumnStateSet('last_gift_on', null, record: $nonDonor);
});

it('marks the people who share a household', function () {
    $household = Household::factory()->create(['name' => 'Lovelace Household']);
    $primary = Constituent::factory()->inHousehold($household, HouseholdRole::Primary)->create();
    $spouse = Constituent::factory()->inHousehold($household)->create();
    $solo = Constituent::factory()->create();
    $organization = Constituent::factory()->organization()->create();

    listConstituents()
        ->assertTableColumnStateSet('household.name', 'Lovelace Household', record: $primary)
        ->assertTableColumnStateSet('household.name', 'Lovelace Household', record: $spouse)
        ->assertTableColumnStateSet('household.name', null, record: $solo)
        ->assertTableColumnStateSet('household.name', null, record: $organization);
});

it('searches by name or email address', function (string $search, array $found) {
    $people = [
        'ada' => Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']),
        'grace' => Constituent::factory()->create(['first_name' => 'Grace', 'last_name' => 'Hopper']),
        'credit union' => Constituent::factory()->organization()->create(['organization_name' => 'Summit Path Credit Union']),
    ];
    EmailAddress::factory()->create(['constituent_id' => $people['grace']->id, 'email' => 'admiral@example.org']);

    listConstituents()
        ->searchTable($search)
        ->assertCanSeeTableRecords(collect($people)->only($found))
        ->assertCanNotSeeTableRecords(collect($people)->except($found));
})->with([
    'a first name' => ['ada', ['ada']],
    'a last name' => ['Hopper', ['grace']],
    'an organization' => ['summit', ['credit union']],
    'an email address' => ['admiral@', ['grace']],
]);

it('filters by individual or organization', function () {
    $person = Constituent::factory()->create();
    $organization = Constituent::factory()->organization()->create();

    listConstituents()
        ->filterTable('type', ConstituentType::Organization->value)
        ->assertCanSeeTableRecords([$organization])
        ->assertCanNotSeeTableRecords([$person])
        ->filterTable('type', ConstituentType::Individual->value)
        ->assertCanSeeTableRecords([$person])
        ->assertCanNotSeeTableRecords([$organization]);
});

it('hides archived records until they are asked for', function () {
    $inUse = Constituent::factory()->create();
    $archived = Constituent::factory()->archived()->create();

    listConstituents()
        ->assertCanSeeTableRecords([$inUse])
        ->assertCanNotSeeTableRecords([$archived])
        ->filterTable('archived', true)
        ->assertCanSeeTableRecords([$archived])
        ->assertCanNotSeeTableRecords([$inUse])
        ->filterTable('archived', false)
        ->assertCanSeeTableRecords([$inUse, $archived]);
});

it('creates a person with a household of their own', function () {
    $page = listConstituents()
        ->callAction('create', data: [
            'type' => ConstituentType::Individual->value,
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'preferred_name' => 'Addie',
            'email' => 'Ada@Example.org',
            'phone' => '+15035550100',
            'do_not_mail' => true,
        ])
        ->assertHasNoErrors()
        ->assertNotified('Ada Lovelace added');

    $ada = Constituent::query()->sole();

    $page->assertRedirect(ConstituentResource::getUrl('view', ['record' => $ada]));

    expect($ada->only(['type', 'display_name', 'sort_name', 'preferred_name', 'household_role', 'do_not_mail', 'do_not_email']))->toBe([
        'type' => ConstituentType::Individual,
        'display_name' => 'Ada Lovelace',
        'sort_name' => 'Lovelace, Ada',
        'preferred_name' => 'Addie',
        'household_role' => HouseholdRole::Primary,
        'do_not_mail' => true,
        'do_not_email' => false,
    ])
        ->and($ada->household?->members()->count())->toBe(1)
        ->and($ada->primaryEmail?->email)->toBe('ada@example.org')
        ->and($ada->primaryPhone?->number)->toBe('+15035550100');
    $this->assertDatabaseCount('addresses', 0);
});

it('creates an organization without a household', function () {
    listConstituents()
        ->callAction('create', data: [
            'type' => ConstituentType::Organization->value,
            'organization_name' => 'Summit Path Credit Union',
        ])
        ->assertHasNoErrors()
        ->assertNotified('Summit Path Credit Union added');

    expect(Constituent::query()->sole()->only(['type', 'display_name', 'household_id']))->toBe([
        'type' => ConstituentType::Organization,
        'display_name' => 'Summit Path Credit Union',
        'household_id' => null,
    ]);
    $this->assertDatabaseCount('households', 0);
});

it('gives a new person\'s household the mailing address', function () {
    listConstituents()
        ->callAction('create', data: [
            'type' => ConstituentType::Individual->value,
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'address' => ['line1' => '12 Analytical Way', 'line2' => 'Unit 3', 'city' => 'Portland', 'region' => 'OR', 'postal_code' => '97205'],
        ])
        ->assertHasNoErrors();

    expect(Address::query()->sole()->only(['household_id', 'constituent_id', 'type', 'line1', 'line2', 'city', 'region', 'postal_code', 'country', 'is_primary']))->toBe([
        'household_id' => Constituent::query()->sole()->household_id,
        'constituent_id' => null,
        'type' => AddressType::Home,
        'line1' => '12 Analytical Way',
        'line2' => 'Unit 3',
        'city' => 'Portland',
        'region' => 'OR',
        'postal_code' => '97205',
        'country' => 'US',
        'is_primary' => true,
    ]);
});

it('gives a new organization its own mailing address', function () {
    listConstituents()
        ->callAction('create', data: [
            'type' => ConstituentType::Organization->value,
            'organization_name' => 'Summit Path Credit Union',
            'address' => ['line1' => '1 Office Park', 'city' => 'Toronto', 'region' => 'ON', 'postal_code' => 'M5V 2T6', 'country' => 'ca'],
        ])
        ->assertHasNoErrors();

    expect(Address::query()->sole()->only(['household_id', 'constituent_id', 'type', 'line1', 'country', 'is_primary']))->toBe([
        'household_id' => null,
        'constituent_id' => Constituent::query()->sole()->id,
        'type' => AddressType::Work,
        'line1' => '1 Office Park',
        'country' => 'CA',
        'is_primary' => true,
    ]);
});

it('needs a whole mailing address or none', function (array $address, array $errors) {
    listConstituents()
        ->callAction('create', data: ['type' => ConstituentType::Individual->value, 'last_name' => 'Lovelace', 'address' => $address])
        ->assertHasFormErrors($errors);

    $this->assertDatabaseCount('constituents', 0);
    $this->assertDatabaseCount('addresses', 0);
})->with([
    'a city without a street address' => [['city' => 'Portland'], ['address.line1' => 'required_with']],
    'a country that is not a two-letter code' => [['line1' => '12 Analytical Way', 'country' => 'USA'], ['address.country' => 'size']],
]);

it('creates no one when the mailing address is refused', function () {
    listConstituents()
        ->callAction('create', data: [
            'type' => ConstituentType::Individual->value,
            'last_name' => 'Lovelace',
            'address' => ['line1' => '12 Analytical Way', 'country' => 'éé'],
        ])
        ->assertNotified('That could not be saved')
        ->assertActionHalted('create');

    $this->assertDatabaseCount('constituents', 0);
    $this->assertDatabaseCount('households', 0);
    $this->assertDatabaseCount('addresses', 0);
});

it('needs a name before it creates anyone', function (array $data, array $errors) {
    listConstituents()
        ->callAction('create', data: $data)
        ->assertHasFormErrors($errors);

    $this->assertDatabaseCount('constituents', 0);
    $this->assertDatabaseCount('households', 0);
})->with([
    'a person with no name' => [['type' => 'individual'], ['last_name']],
    'an organization with no name' => [['type' => 'organization'], ['organization_name' => 'required']],
    'an email address that is not one' => [['type' => 'individual', 'last_name' => 'Lovelace', 'email' => 'not-an-address'], ['email' => 'email']],
]);
