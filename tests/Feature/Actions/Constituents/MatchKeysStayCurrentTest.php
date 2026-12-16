<?php

declare(strict_types=1);

use App\Actions\Addresses\Data\AddressData;
use App\Actions\Addresses\ManageAddressesAction;
use App\Actions\Constituents\CreateConstituentAction;
use App\Actions\Constituents\Data\ConstituentData;
use App\Actions\Constituents\MergeConstituentsAction;
use App\Actions\Constituents\SyncPrimaryContactAction;
use App\Actions\Constituents\UpdateConstituentAction;
use App\Actions\Households\ManageHouseholdMembersAction;
use App\Actions\Payments\ApplyGivingDetailsAction;
use App\Actions\Payments\ResolveGatewayDonorAction;
use App\Contracts\Payments\Data\GatewayDonor;
use App\Contracts\Payments\Data\GivingDetails;
use App\Enums\ImportType;
use App\Mcp\Servers\DonorOsServer;
use App\Mcp\Tools\CreateDonorTool;
use App\Mcp\Tools\UpdateDonorContactTool;
use App\Models\Constituent;
use App\Models\ConstituentMatchKey;
use App\Models\OrganizationSetting;
use App\Models\User;
use App\Services\Constituents\MatchKeyService;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

/*
 * Every way a name, an email address, a phone number, an address, or a
 * household's members can change leaves each constituent with exactly the
 * match keys its details come to.
 */

/**
 * Expect the keys on file for every constituent to be the ones its details
 * come to now.
 */
function expectMatchKeysToBeCurrent(): void
{
    $constituents = Constituent::query()->orderBy('id')->get();

    foreach ($constituents as $constituent) {
        $wanted = collect(app(MatchKeyService::class)->keysFor($constituent->fresh()))
            ->map(fn (array $key): string => "{$key['kind']->value}: {$key['key']}")
            ->sort()
            ->values()
            ->all();

        expect(matchKeysOf($constituent))->toBe($wanted);
    }

    expect(ConstituentMatchKey::query()->whereNotIn('constituent_id', $constituents->modelKeys())->count())->toBe(0);
}

function person(string $firstName, string $lastName, mixed ...$details): Constituent
{
    return app(CreateConstituentAction::class)->handle(ConstituentData::individual($firstName, $lastName, ...$details));
}

it('gives a new constituent the keys of what they came with', function () {
    $elena = person('Elena', 'Morales');
    app(ManageAddressesAction::class)->add($elena->household, new AddressData('12 Mill Street', postalCode: '97477'));

    $marco = person('Marco', 'Morales', household: $elena->household);
    $hardware = app(CreateConstituentAction::class)->handle(ConstituentData::organization('Riverbend Hardware'));

    expect(matchKeysOf($marco))->toBe(['name_postal: marcomorales|97477', 'name_street: marcomorales|12 mill st', 'phonetic: M642|m|97477'])
        ->and(matchKeysOf($hardware))->toBe([]);

    expectMatchKeysToBeCurrent();
});

it('follows a change of name', function () {
    $elena = person('Elena', 'Morales');
    app(SyncPrimaryContactAction::class)->handle($elena, email: 'elena@example.org');

    app(UpdateConstituentAction::class)->handle($elena, ConstituentData::individual('Elena', 'Morales-Ruiz'));

    expect(matchKeysOf($elena))->toBe(['email: elena@example.org', 'email_name: elenamoralesruiz|elena@example.org']);

    expectMatchKeysToBeCurrent();
});

it('follows an email address and a phone number', function () {
    $elena = person('Elena', 'Morales');

    app(SyncPrimaryContactAction::class)->handle($elena, email: 'Elena@Example.org', phone: '(541) 555-0101');
    app(SyncPrimaryContactAction::class)->handle($elena, email: 'em@work.example');

    expect(matchKeysOf($elena))->toBe([
        'email: elena@example.org',
        'email: em@work.example',
        'email_name: elenamorales|elena@example.org',
        'email_name: elenamorales|em@work.example',
        'phone: 5415550101',
        'phone_name: elenamorales|5415550101',
    ]);

    expectMatchKeysToBeCurrent();
});

it('follows an address of a constituent\'s own as it is added, changed, and removed', function () {
    $addresses = app(ManageAddressesAction::class);
    $elena = person('Elena', 'Morales');

    $address = $addresses->add($elena, new AddressData('12 Mill Street', postalCode: '97477'));
    expect(matchKeysOf($elena))->toBe(['name_postal: elenamorales|97477', 'name_street: elenamorales|12 mill st', 'phonetic: M642|e|97477']);

    $addresses->update($address, new AddressData('40 Oak Avenue', postalCode: '97401'));
    expect(matchKeysOf($elena))->toBe(['name_postal: elenamorales|97401', 'name_street: elenamorales|40 oak ave', 'phonetic: M642|e|97401']);

    $addresses->remove($address);
    expect(matchKeysOf($elena))->toBe([]);

    expectMatchKeysToBeCurrent();
});

it('follows a household\'s address for every member', function () {
    $addresses = app(ManageAddressesAction::class);
    $elena = person('Elena', 'Morales');
    $marco = person('Marco', 'Morales', household: $elena->household);

    $address = $addresses->add($elena->household, new AddressData('12 Mill Street', postalCode: '97477'));
    expect(matchKeysOf($elena))->toContain('name_street: elenamorales|12 mill st')
        ->and(matchKeysOf($marco))->toContain('name_street: marcomorales|12 mill st');
    expectMatchKeysToBeCurrent();

    $addresses->update($address, new AddressData('40 Oak Avenue', postalCode: '97401'));
    expect(matchKeysOf($marco))->toBe(['name_postal: marcomorales|97401', 'name_street: marcomorales|40 oak ave', 'phonetic: M642|m|97401']);
    expectMatchKeysToBeCurrent();

    $addresses->remove($address);
    expect(matchKeysOf($elena))->toBe([])
        ->and(matchKeysOf($marco))->toBe([]);
});

it('follows a person into and out of a household', function () {
    $members = app(ManageHouseholdMembersAction::class);
    $elena = person('Elena', 'Morales');
    $marco = person('Marco', 'Diaz');
    app(ManageAddressesAction::class)->add($elena->household, new AddressData('12 Mill Street', postalCode: '97477'));

    $members->add($elena->household, $marco);
    expect(matchKeysOf($marco))->toBe(['name_postal: marcodiaz|97477', 'name_street: marcodiaz|12 mill st', 'phonetic: D200|m|97477']);
    expectMatchKeysToBeCurrent();

    $members->remove($marco->refresh());
    expect(matchKeysOf($marco))->toBe([])
        ->and(matchKeysOf($elena))->toContain('name_street: elenamorales|12 mill st');
    expectMatchKeysToBeCurrent();
});

it('follows a merge, for the record kept and for a duplicate that is archived', function () {
    $kept = person('Elena', 'Morales');
    $duplicate = person('Elena', 'Morales');
    $withGifts = person('E.', 'Morales');
    app(SyncPrimaryContactAction::class)->handle($duplicate, email: 'elena@example.org');
    app(SyncPrimaryContactAction::class)->handle($withGifts, phone: '541-555-0101');
    recordGift($withGifts, 5_000);

    app(MergeConstituentsAction::class)->handle($kept, $duplicate);

    expect(matchKeysOf($kept))->toBe(['email: elena@example.org', 'email_name: elenamorales|elena@example.org'])
        ->and(Constituent::query()->whereKey($duplicate->id)->exists())->toBeFalse();
    expectMatchKeysToBeCurrent();

    app(MergeConstituentsAction::class)->handle($kept, $withGifts);

    expect(matchKeysOf($kept))->toContain('phone_name: elenamorales|5415550101')
        ->and($withGifts->refresh()->isArchived())->toBeTrue()
        ->and(matchKeysOf($withGifts))->toBe([]);
    expectMatchKeysToBeCurrent();
});

it('follows an import', function () {
    organizationReadyForReceipts();

    runImport(checkImport(ImportType::Constituents, <<<'CSV'
        Donor ID,First Name,Last Name,Organization,Email,Phone,Address,City,State,Zip,Household ID
        C-1,Ada,Lovelace,,Ada@Example.org,(541) 555-0101,12 Analytical Way,Springfield,OR,97477,H-1
        C-2,Charles,Babbage,,,,12 Analytical Way,Springfield,OR,97477,H-1
        C-3,,,Difference Engines Ltd,office@engines.example,,1 Foundry Road,Eugene,OR,97401,
        CSV));

    $ada = Constituent::query()->where('first_name', 'Ada')->sole();
    $charles = Constituent::query()->where('first_name', 'Charles')->sole();

    expect(matchKeysOf($ada))->toContain('email_name: adalovelace|ada@example.org', 'phone_name: adalovelace|5415550101', 'name_street: adalovelace|12 analytical way')
        ->and(matchKeysOf($charles))->toBe(['name_postal: charlesbabbage|97477', 'name_street: charlesbabbage|12 analytical way', 'phonetic: B120|c|97477']);

    expectMatchKeysToBeCurrent();
});

it('follows what an AI connection drafts', function () {
    OrganizationSetting::factory()->create();
    Passport::actingAs(User::factory()->create(), ['mcp:read', 'mcp:write']);

    DonorOsServer::tool(CreateDonorTool::class, [
        'first_name' => 'Amara',
        'last_name' => 'Osei',
        'email' => 'amara@example.org',
        'address_line1' => '12 Harbor Lane',
        'postal_code' => '04101',
    ])->assertOk();

    $amara = Constituent::query()->sole();

    DonorOsServer::tool(UpdateDonorContactTool::class, ['donor_id' => $amara->id, 'phone' => '207-555-0142'])->assertOk();

    expect(matchKeysOf($amara))->toContain('email_name: amaraosei|amara@example.org', 'phone_name: amaraosei|2075550142', 'name_street: amaraosei|12 harbor ln');

    expectMatchKeysToBeCurrent();
});

it('follows a donor who arrives through the payment gateway', function () {
    $donor = app(ResolveGatewayDonorAction::class)->handle('stripe', new GatewayDonor('cus_1', 'Ada@Example.org', 'Ada Lovelace'));

    app(ApplyGivingDetailsAction::class)->keepAddress($donor, new GivingDetails(
        addressLine1: '12 Analytical Way',
        addressCity: 'Springfield',
        addressRegion: 'OR',
        addressPostalCode: '97477',
        addressCountry: 'US',
    ));

    expect(matchKeysOf($donor))->toContain('email_name: adalovelace|ada@example.org', 'name_postal: adalovelace|97477');

    expectMatchKeysToBeCurrent();
});

it('leaves the keys alone when the change is rolled back', function () {
    $elena = person('Elena', 'Morales');
    app(SyncPrimaryContactAction::class)->handle($elena, email: 'elena@example.org');
    $before = matchKeysOf($elena);

    try {
        DB::transaction(function () use ($elena): void {
            app(SyncPrimaryContactAction::class)->handle($elena, email: 'em@work.example');

            throw new RuntimeException('Something later in the same work failed.');
        });
    } catch (RuntimeException) {
        // The work is undone, and its keys with it.
    }

    expect(matchKeysOf($elena))->toBe($before);

    expectMatchKeysToBeCurrent();
});
