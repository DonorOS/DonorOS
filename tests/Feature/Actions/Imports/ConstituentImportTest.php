<?php

declare(strict_types=1);

use App\Enums\ConstituentType;
use App\Enums\DuplicatePolicy;
use App\Enums\HouseholdRole;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Models\Address;
use App\Models\Affiliation;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\ExternalReference;
use App\Models\Household;
use App\Models\ImportRunRow;
use App\Models\OrganizationSetting;
use App\Models\PhoneNumber;
use App\Services\Imports\ImportRunService;
use App\Services\Organization\OrganizationSettingsService;

/*
 * A file of constituents, from the upload to the records it makes. The
 * check writes to none of the records. The import writes through the same
 * actions the workspace uses.
 */

const PEOPLE_CSV = <<<'CSV'
    Donor ID,First Name,Last Name,Organization,Email,Phone,Address,Address 2,City,State,Zip,Household ID,Do Not Mail
    C-1001,Ada,Lovelace,,Ada@Example.org,(541) 555-0101,12 Analytical Way,Flat 2,Springfield,or,97477,H-1,
    C-1002,Charles,Babbage,,charles@example.org,,12 Analytical Way,Flat 2,Springfield,OR,97477,H-1,
    C-1003,,,Difference Engines Ltd,office@engines.example,541-555-0102,1 Foundry Road,,Eugene,OR,97401,,
    C-1004,Grace,Hopper,,,,9 Navy Yard,,Boston,MA,2134,,Yes
    CSV;

/**
 * A constituent with an email address.
 *
 * @param  array<string, mixed>  $attributes
 */
function importedDonorWithEmail(string $email, array $attributes = []): Constituent
{
    $constituent = Constituent::factory()->create($attributes);
    EmailAddress::factory()->primary()->create(['constituent_id' => $constituent->id, 'email' => $email]);

    return $constituent;
}

beforeEach(fn () => organizationReadyForReceipts());

it('checks a file without writing a single record', function () {
    $run = checkImport(ImportType::Constituents, PEOPLE_CSV);

    expect($run->status)->toBe(ImportRunStatus::Ready)
        ->and($run->only(['row_count', 'new_count', 'match_count', 'issue_count']))
        ->toBe(['row_count' => 4, 'new_count' => 4, 'match_count' => 0, 'issue_count' => 0])
        ->and(importRows($run))->toBe([2 => ['new', null], 3 => ['new', null], 4 => ['new', null], 5 => ['new', null]]);

    foreach (['constituents', 'households', 'addresses', 'email_addresses', 'phone_numbers', 'external_references', 'gifts'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
});

it('imports people, organizations, households, and addresses', function () {
    $run = runImport(checkImport(ImportType::Constituents, PEOPLE_CSV));

    $ada = Constituent::query()->where('first_name', 'Ada')->sole();
    $charles = Constituent::query()->where('first_name', 'Charles')->sole();
    $engines = Constituent::query()->where('type', ConstituentType::Organization)->sole();
    $grace = Constituent::query()->where('first_name', 'Grace')->sole();

    expect($run->status)->toBe(ImportRunStatus::Finished)
        ->and($run->only(['created_count', 'updated_count', 'skipped_count', 'failed_count', 'processed_count']))
        ->toBe(['created_count' => 4, 'updated_count' => 0, 'skipped_count' => 0, 'failed_count' => 0, 'processed_count' => 4])
        ->and(importRows($run))->toBe([
            2 => ['created', 'Imported as Ada Lovelace.'],
            3 => ['created', 'Imported as Charles Babbage.'],
            4 => ['created', 'Imported as Difference Engines Ltd.'],
            5 => ['created', 'Imported as Grace Hopper.'],
        ])
        ->and($run->rows()->orderBy('row_number')->pluck('constituent_id')->all())->toBe([$ada->id, $charles->id, $engines->id, $grace->id])
        // Two people with one household ID share a household and its address.
        ->and($charles->household_id)->toBe($ada->household_id)
        ->and($ada->household_role)->toBe(HouseholdRole::Primary)
        ->and($charles->household_role)->toBe(HouseholdRole::Other)
        ->and(Household::query()->count())->toBe(2)
        ->and($ada->household->externalReferences()->pluck('external_id', 'source')->all())->toBe(['legacy_import' => 'H-1'])
        ->and($ada->household->addresses()->sole()->only(['line1', 'line2', 'city', 'region', 'postal_code', 'country', 'is_primary']))
        ->toBe(['line1' => '12 Analytical Way', 'line2' => 'Flat 2', 'city' => 'Springfield', 'region' => 'OR', 'postal_code' => '97477', 'country' => 'US', 'is_primary' => true])
        ->and($charles->addresses()->count())->toBe(0)
        ->and($ada->primaryEmail?->email)->toBe('ada@example.org')
        ->and($ada->primaryPhone?->number)->toBe('(541) 555-0101')
        ->and($ada->externalReferences()->pluck('external_id', 'source')->all())->toBe(['legacy_import' => 'C-1001'])
        // An organization has no household and owns its address.
        ->and($engines->only(['organization_name', 'household_id']))->toBe(['organization_name' => 'Difference Engines Ltd', 'household_id' => null])
        ->and($engines->addresses()->sole()->only(['line1', 'postal_code', 'is_primary']))->toBe(['line1' => '1 Foundry Road', 'postal_code' => '97401', 'is_primary' => true])
        // A ZIP code gets back the zero a spreadsheet dropped.
        ->and($grace->household->addresses()->sole()->postal_code)->toBe('02134')
        ->and($grace->do_not_mail)->toBeTrue()
        ->and($ada->do_not_mail)->toBeFalse()
        ->and(EmailAddress::query()->count())->toBe(3)
        ->and(PhoneNumber::query()->count())->toBe(2);
});

it('gives each person of a household the role their row states, in whatever order the rows come', function (array $rows, array $roles, string $salutation) {
    $run = runImport(checkImport(ImportType::Constituents, "First Name,Last Name,Household ID,Household Role\n".implode("\n", $rows)."\n"));

    expect($run->failed_count)->toBe(0)
        ->and(Constituent::query()->orderBy('id')->get()->mapWithKeys(fn (Constituent $person): array => [$person->first_name => $person->household_role?->value])->all())->toBe($roles)
        ->and(Household::query()->sole()->formal_salutation)->toBe($salutation);
})->with([
    'the primary member first' => [['Ada,Vale,H-1,Primary', 'Ben,Vale,H-1,Spouse'], ['Ada' => 'primary', 'Ben' => 'spouse'], 'Ada and Ben Vale'],
    'the spouse first' => [['Ben,Vale,H-1,Spouse', 'Ada,Vale,H-1,Head of Household'], ['Ben' => 'spouse', 'Ada' => 'primary'], 'Ada and Ben Vale'],
    'a child first, then the couple' => [['Cy,Vale,H-1,Son', 'Ben,Vale,H-1,Husband', 'Ada,Vale,H-1,Primary'], ['Cy' => 'child', 'Ben' => 'spouse', 'Ada' => 'primary'], 'Ada and Ben Vale'],
    'the spouse first, and no role for the other' => [['Ben,Vale,H-1,Partner', 'Ada,Vale,H-1,'], ['Ben' => 'spouse', 'Ada' => 'primary'], 'Ada and Ben Vale'],
    'no role for the first' => [['Ada,Vale,H-1,', 'Ben,Vale,H-1,Wife'], ['Ada' => 'primary', 'Ben' => 'spouse'], 'Ada and Ben Vale'],
    'two who each say they are the primary member' => [['Ada,Vale,H-1,Primary', 'Ben,Vale,H-1,Primary'], ['Ada' => 'primary', 'Ben' => 'other'], 'Ada Vale'],
    'no role for either' => [['Ada,Vale,H-1,', 'Ben,Vale,H-1,'], ['Ada' => 'primary', 'Ben' => 'other'], 'Ada Vale'],
]);

it('leaves the primary member of a household on file as they are', function () {
    runImport(checkImport(ImportType::Constituents, "First Name,Last Name,Household ID\nAda,Vale,H-1\n"));
    runImport(checkImport(ImportType::Constituents, "First Name,Last Name,Household ID,Household Role\nBen,Vale,H-1,Primary\nCy,Vale,H-1,Child\n"));

    expect(Constituent::query()->orderBy('id')->get()->map(fn (Constituent $person): ?HouseholdRole => $person->household_role)->all())
        ->toBe([HouseholdRole::Primary, HouseholdRole::Other, HouseholdRole::Child]);
});

it('takes a role it does not know as a problem with the row, and one without a household as nothing', function () {
    $run = checkImport(ImportType::Constituents, "First Name,Last Name,Organization,Household ID,Household Role\nAda,Vale,,H-1,Executor\nBen,Vale,,,Spouse\n,,Vale Foundation,,Trustee\n");

    expect(importRows($run))->toBe([
        2 => ['issue', '"Executor" is not a role in a household DonorOS knows. Use primary, spouse, child, or other.'],
        3 => ['new', null],
        4 => ['new', null],
    ]);

    runImport($run);

    expect(Constituent::query()->where('first_name', 'Ben')->sole()->household_role)->toBe(HouseholdRole::Primary);
});

it('sets the role of someone an earlier import left without one, when asked to fill in what is blank', function () {
    $people = "Donor ID,First Name,Last Name,Household ID\nC-1,Ada,Vale,H-1\nC-2,Ben,Vale,H-1\nC-3,Cy,Vale,H-1\nC-4,Dee,Vale,H-1\n";
    runImport(checkImport(ImportType::Constituents, $people));
    $ben = Constituent::query()->where('first_name', 'Ben')->sole();

    $run = runImport(checkImport(ImportType::Constituents, <<<'CSV'
        Donor ID,First Name,Last Name,Household ID,Household Role
        C-1,Ada,Vale,H-1,Spouse
        C-2,Ben,Vale,H-1,Spouse
        C-3,Cy,Vale,H-9,Child
        C-4,Dee,Vale,H-1,Primary
        CSV), DuplicatePolicy::UpdateBlanks);

    // Only a role nobody has set is filled in, and only in the household the row names.
    expect(importRows($run))->toBe([
        2 => ['skipped', 'Already on file as Ada Vale, with nothing blank to fill in.'],
        3 => ['updated', 'Added to Ben Vale: role in the household.'],
        4 => ['skipped', 'Already on file as Cy Vale, with nothing blank to fill in.'],
        5 => ['skipped', 'Already on file as Dee Vale, with nothing blank to fill in.'],
    ])
        ->and($ben->refresh()->household_role)->toBe(HouseholdRole::Spouse)
        ->and($ben->household?->formal_salutation)->toBe('Ada and Ben Vale');
});

it('counts the households with someone whose role in them is not given', function (array $rows, int $count) {
    $run = checkImport(ImportType::Constituents, "First Name,Last Name,Household ID,Household Role\n".implode("\n", $rows)."\n");

    expect(app(ImportRunService::class)->unstatedHouseholdRolesCount($run))->toBe($count)
        ->and(app(ImportRunService::class)->unstatedHouseholdRolesCount(runImport($run)))->toBe($count);
})->with([
    'one of two may say nothing' => [['Ada,Vale,H-1,', 'Ben,Vale,H-1,Spouse'], 0],
    'neither says' => [['Ada,Vale,H-1,', 'Ben,Vale,H-1,'], 1],
    'the primary member says, and the other does not' => [['Ada,Vale,H-1,Primary', 'Ben,Vale,H-1,'], 1],
    'both say' => [['Ada,Vale,H-1,Primary', 'Ben,Vale,H-1,Spouse'], 0],
    'someone on their own' => [['Ada,Vale,H-1,', 'Ben,Vale,H-2,', 'Cy,Vale,,'], 0],
    'two households, one of three people' => [['Ada,Vale,H-1,', 'Ben,Vale,H-1,Spouse', 'Cy,Vale,H-1,', 'Dee,Hart,H-2,', 'Eli,Hart,H-2,'], 2],
]);

it('gives a person their role at the organization their row names, by its ID or by its name', function () {
    $onFile = Constituent::factory()->organization()->create(['organization_name' => 'Northside Bakery']);
    $run = runImport(checkImport(ImportType::Constituents, <<<'CSV'
        Donor ID,First Name,Last Name,Organization,Employer ID,Employer,Affiliation Role,Job Title
        C-1,,,Harbor Fund,,,,
        C-2,Ada,Vale,,C-1,,Board Member,Treasurer
        C-3,Ben,Hart,,,northside bakery,Staff,
        C-4,Cy,Lund,Harbor Fund,,,,Advisor
        C-5,Dee,Moss,,,,Trustee,Chair
        CSV));

    $harbor = Constituent::query()->where('organization_name', 'Harbor Fund')->sole();

    expect(importRows($run))->toBe([
        2 => ['created', 'Imported as Harbor Fund.'],
        3 => ['created', 'Imported as Ada Vale.'],
        4 => ['created', 'Imported as Ben Hart.'],
        5 => ['created', 'Imported as Cy Lund.'],
        6 => ['created', 'Imported as Dee Moss.'],
    ])
        ->and(Affiliation::query()->with('constituent')->orderBy('id')->get()->map(fn (Affiliation $held): array => [
            $held->constituent->display_name, $held->organization_id, $held->role->value, $held->title, $held->is_primary_contact, $held->ended_on,
        ])->all())->toBe([
            ['Ada Vale', $harbor->id, 'board_member', 'Treasurer', false, null],
            ['Ben Hart', $onFile->id, 'employee', null, false, null],
            ['Cy Lund', $harbor->id, 'contact', 'Advisor', false, null],
        ])
        ->and(app(ImportRunService::class)->affiliationsLeftOutCount($run))->toBe(0);
});

it('takes no household for the organization a person belongs to', function () {
    $family = Constituent::factory()->organization()->create(['organization_name' => 'Vale Family Foundation']);
    $run = runImport(checkImport(ImportType::Constituents, <<<'CSV'
        Donor ID,First Name,Last Name,Organization
        C-1,Ada,Vale,Vale Household
        C-2,Ben,Vale,The Vale Family
        C-3,Cy,Vale,Vale Family Foundation
        CSV));

    expect(importRows($run))->toBe([
        2 => ['created', 'Imported as Ada Vale.'],
        3 => ['created', 'Imported as Ben Vale.'],
        4 => ['created', 'Imported as Cy Vale.'],
    ])
        ->and(Affiliation::query()->sole()->organization_id)->toBe($family->id);
});

it('brings a person in without an organization it cannot find, and says so', function () {
    Constituent::factory()->organization()->count(2)->create(['organization_name' => 'Two Rivers']);
    $run = checkImport(ImportType::Constituents, <<<'CSV'
        Donor ID,First Name,Last Name,Organization,Employer ID,Employer
        C-1,Ada,Vale,,,Unknown Works
        C-2,Ben,Hart,,,Two Rivers
        C-3,Cy,Lund,,C-2,
        C-4,Dee,Moss,,C-5,Harbor Fund
        C-5,,,Harbor Fund,,
        CSV);

    // Nothing about the rows needs a person's attention, and the count says what is left behind.
    expect(importRows($run))->toBe(array_fill_keys(range(2, 6), ['new', null]))
        ->and(app(ImportRunService::class)->affiliationsLeftOutCount($run))->toBe(4);

    $run = runImport($run);

    expect(importRows($run))->toBe([
        2 => ['created', 'Imported as Ada Vale. Their organization, Unknown Works, is not on file. Nothing is kept of their role there.'],
        3 => ['created', 'Imported as Ben Hart. More than one organization is named Two Rivers. Nothing is kept of their role there.'],
        4 => ['created', 'Imported as Cy Lund. Their organization, "C-2", is not on file. Nothing is kept of their role there.'],
        5 => ['created', 'Imported as Dee Moss. Their organization, Harbor Fund, is not on file. Nothing is kept of their role there.'],
        6 => ['created', 'Imported as Harbor Fund.'],
    ])
        ->and(app(ImportRunService::class)->affiliationsLeftOutCount($run))->toBe(4)
        ->and(Affiliation::query()->count())->toBe(0);
});

it('takes a role at an organization it does not know as a problem with the row', function () {
    $run = checkImport(ImportType::Constituents, "First Name,Last Name,Employer,Affiliation Role\nAda,Vale,Harbor Fund,Volunteer Captain\n");

    expect(importRows($run))->toBe([2 => ['issue', '"Volunteer Captain" is not a role at an organization DonorOS knows. Use employee, board member, owner, DAF advisor, contact, or other. A job title belongs in a title column.']]);
});

it('adds an organization to someone on file who has never had a role there, when asked to fill in what is blank', function () {
    $people = "Donor ID,First Name,Last Name,Organization\nC-1,,,Harbor Fund\nC-2,Ada,Vale,\nC-3,Ben,Hart,\n";
    runImport(checkImport(ImportType::Constituents, $people));
    $harbor = Constituent::query()->where('organization_name', 'Harbor Fund')->sole();
    $ben = Constituent::query()->where('first_name', 'Ben')->sole();
    Affiliation::factory()->create(['constituent_id' => $ben->id, 'organization_id' => $harbor->id, 'ended_on' => '2024-01-31']);
    $again = "Donor ID,First Name,Last Name,Employer ID,Job Title\nC-2,Ada,Vale,C-1,Controller\nC-3,Ben,Hart,C-1,Clerk\n";

    runImport(checkImport(ImportType::Constituents, $again), DuplicatePolicy::Skip);
    expect(Affiliation::query()->count())->toBe(1);

    expect(importRows(runImport(checkImport(ImportType::Constituents, $again), DuplicatePolicy::UpdateBlanks)))->toBe([
        2 => ['updated', 'Added to Ada Vale: role at their organization.'],
        3 => ['skipped', 'Already on file as Ben Hart, with nothing blank to fill in.'],
    ])
        ->and($harbor->affiliates()->count())->toBe(2);
});

it('gives someone who joins a household at another address an address of their own', function () {
    runImport(checkImport(ImportType::Constituents, <<<'CSV'
        First Name,Last Name,Address,City,State,Zip,Household ID
        Ada,Lovelace,12 Analytical Way,Springfield,OR,97477,H-1
        Byron,Lovelace,4 College Lane,Corvallis,OR,97330,H-1
        CSV));

    $byron = Constituent::query()->where('first_name', 'Byron')->sole();

    expect($byron->household->members()->count())->toBe(2)
        ->and($byron->household->addresses()->sole()->line1)->toBe('12 Analytical Way')
        ->and($byron->addresses()->sole()->only(['line1', 'is_primary']))->toBe(['line1' => '4 College Lane', 'is_primary' => true]);
});

it('reads a full name, and tells a person from an organization', function () {
    runImport(checkImport(ImportType::Constituents, <<<'CSV'
        Name,Type,Email
        "Lovelace, Ada",Individual,ada@example.org
        Grace Hopper,,grace@example.org
        Analytical Society,Organization,
        Babbage & Sons,Company,
        CSV));

    expect(Constituent::query()->orderBy('id')->get()->map->only(['type', 'first_name', 'last_name', 'organization_name'])->all())->toBe([
        ['type' => ConstituentType::Individual, 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'organization_name' => null],
        ['type' => ConstituentType::Individual, 'first_name' => 'Grace', 'last_name' => 'Hopper', 'organization_name' => null],
        ['type' => ConstituentType::Organization, 'first_name' => null, 'last_name' => null, 'organization_name' => 'Analytical Society'],
        ['type' => ConstituentType::Organization, 'first_name' => null, 'last_name' => null, 'organization_name' => 'Babbage & Sons'],
    ]);
});

it('finds the constituent a row describes', function (Closure $onFile, string $row, ?string $found) {
    $existing = $onFile();

    $run = checkImport(ImportType::Constituents, "Donor ID,First Name,Last Name,Organization,Email,Address,Zip\n{$row}\n");

    expect(importRows($run))->toBe([2 => $found === null ? ['new', null] : ['match', $found]])
        ->and($run->rows()->sole()->constituent_id)->toBe($found === null ? null : $existing->id);
})->with([
    'by legacy ID, whatever else differs' => [
        function () {
            $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
            ExternalReference::factory()->create(['referenceable_type' => 'constituent', 'referenceable_id' => $ada->id, 'source' => 'legacy_import', 'external_id' => 'C-1001']);

            return $ada;
        },
        'C-1001,Augusta,King,,other@example.org,,',
        'Already on file as Ada Lovelace, with the same legacy ID.',
    ],
    'by email and name, in any case' => [
        fn () => importedDonorWithEmail('ada@example.org', ['first_name' => 'Ada', 'last_name' => 'Lovelace']),
        ',ADA,lovelace,,Ada@Example.ORG,,',
        'Already on file as Ada Lovelace, with the same email and name.',
    ],
    'not by an email that someone else in the family shares' => [
        fn () => importedDonorWithEmail('family@example.org', ['first_name' => 'Ada', 'last_name' => 'Lovelace']),
        ',Byron,Lovelace,,family@example.org,,',
        null,
    ],
    'by name and postal code' => [
        function () {
            $ada = personOnFile('Ada', 'Lovelace', postalCode: '97477-1234');
            buildMatchKeys();

            return $ada;
        },
        ',Ada,Lovelace,,,12 Analytical Way,97477',
        'Already on file as Ada Lovelace, with the same name and postal code.',
    ],
    'by name and postal code, however the name is set down' => [
        function () {
            $ada = personOnFile('Mary-Anne', "O'Neil", postalCode: '97477');
            buildMatchKeys();

            return $ada;
        },
        ',maryanne,ONEIL,,,12 Analytical Way,97477-1234',
        "Already on file as Mary-Anne O'Neil, with the same name and postal code.",
    ],
    'by name and postal code, before every record has its match keys' => [
        function () {
            $ada = personOnFile('Ada', 'Lovelace', postalCode: '97477-1234');
            OrganizationSetting::query()->update(['match_keys_built_at' => null]);
            app(OrganizationSettingsService::class)->forget();

            return $ada;
        },
        ',Ada,Lovelace,,,12 Analytical Way,97477',
        'Already on file as Ada Lovelace, with the same name and postal code.',
    ],
    'not an organization of a person\'s name in the same postal code' => [
        function () {
            $organization = Constituent::factory()->organization()->create(['organization_name' => 'Ada Lovelace']);
            Address::factory()->ownedBy($organization)->primary()->create(['postal_code' => '97477']);
            buildMatchKeys();

            return $organization;
        },
        ',Ada,Lovelace,,,12 Analytical Way,97477',
        null,
    ],
    'not by a name alone' => [
        fn () => Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']),
        ',Ada,Lovelace,,,,',
        null,
    ],
    'an organization by its name' => [
        fn () => Constituent::factory()->organization()->create(['organization_name' => 'Difference Engines Ltd']),
        ',,,difference engines ltd,,,',
        'Already on file as Difference Engines Ltd, with the same name.',
    ],
]);

it('does what it was told with a row that is already on file', function (DuplicatePolicy $policy, array $rows, int $constituents, array $ada) {
    $existing = importedDonorWithEmail('ada@example.org', ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'prefix' => null]);

    $run = checkImport(ImportType::Constituents, <<<'CSV'
        Donor ID,Prefix,First Name,Last Name,Email,Phone,Address,City,State,Zip
        C-1001,Lady,ADA,LOVELACE,ada@example.org,541-555-0101,12 Analytical Way,Springfield,OR,97477
        C-1002,,Grace,Hopper,grace@example.org,,,,,
        CSV);

    expect($run->only(['new_count', 'match_count']))->toBe(['new_count' => 1, 'match_count' => 1]);

    $run = runImport($run, $policy);
    $existing->refresh();

    expect(importRows($run))->toBe($rows)
        ->and(Constituent::query()->count())->toBe($constituents)
        ->and([
            'name' => $existing->display_name,
            'prefix' => $existing->prefix,
            'phone' => $existing->primaryPhone?->number,
            'address' => $existing->household->addresses()->value('line1'),
            'legacy_id' => $existing->externalReferences()->value('external_id'),
            'emails' => $existing->emailAddresses()->count(),
        ])->toBe($ada);
})->with([
    'skip' => [
        DuplicatePolicy::Skip,
        [2 => ['skipped', 'Already on file as Ada Lovelace.'], 3 => ['created', 'Imported as Grace Hopper.']],
        2,
        // The record is left as it is, and is known by the row's ID from now on.
        ['name' => 'Ada Lovelace', 'prefix' => null, 'phone' => null, 'address' => null, 'legacy_id' => 'C-1001', 'emails' => 1],
    ],
    'fill in what is blank' => [
        DuplicatePolicy::UpdateBlanks,
        [2 => ['updated', 'Added to Ada Lovelace: prefix, phone, address, legacy ID.'], 3 => ['created', 'Imported as Grace Hopper.']],
        2,
        ['name' => 'Ada Lovelace', 'prefix' => 'Lady', 'phone' => '541-555-0101', 'address' => '12 Analytical Way', 'legacy_id' => 'C-1001', 'emails' => 1],
    ],
    'create new' => [
        DuplicatePolicy::CreateNew,
        [2 => ['created', 'Imported as ADA LOVELACE.'], 3 => ['created', 'Imported as Grace Hopper.']],
        3,
        ['name' => 'Ada Lovelace', 'prefix' => null, 'phone' => null, 'address' => null, 'legacy_id' => null, 'emails' => 1],
    ],
]);

it('replaces nothing on file, adds an opt-out, and never takes one away', function () {
    $ada = importedDonorWithEmail('ada@example.org', ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'do_not_email' => true, 'do_not_mail' => false]);
    PhoneNumber::factory()->primary()->create(['constituent_id' => $ada->id, 'number' => '541-555-0100']);
    Address::factory()->primary()->create(['household_id' => $ada->household_id, 'line1' => '1 Byron Road']);

    $run = runImport(checkImport(ImportType::Constituents, <<<'CSV'
        First Name,Last Name,Email,Phone,Address,City,Do Not Email,Do Not Mail
        Ada,Lovelace,ada@example.org,541-555-9999,99 Other Street,Springfield,No,Yes
        CSV), DuplicatePolicy::UpdateBlanks);

    expect(importRows($run))->toBe([2 => ['updated', 'Added to Ada Lovelace: do not mail.']])
        ->and($ada->refresh()->only(['do_not_email', 'do_not_mail']))->toBe(['do_not_email' => true, 'do_not_mail' => true])
        ->and($ada->phoneNumbers()->pluck('number')->all())->toBe(['541-555-0100'])
        ->and(Address::query()->pluck('line1')->all())->toBe(['1 Byron Road']);
});

it('says when a record on file has nothing blank to fill in', function () {
    importedDonorWithEmail('ada@example.org', ['first_name' => 'Ada', 'last_name' => 'Lovelace']);

    $run = runImport(checkImport(ImportType::Constituents, "First Name,Last Name,Email\nAda,Lovelace,ada@example.org\n"), DuplicatePolicy::UpdateBlanks);

    expect(importRows($run))->toBe([2 => ['skipped', 'Already on file as Ada Lovelace, with nothing blank to fill in.']])
        ->and($run->only(['updated_count', 'skipped_count']))->toBe(['updated_count' => 0, 'skipped_count' => 1]);
});

it('imports one email address and one phone number, and counts the constituents who have more', function () {
    $run = checkImport(ImportType::Constituents, <<<'CSV'
        First Name,Last Name,Email,Email 2,Home Phone,Mobile
        Ada,Lovelace,ada@example.org,ada@work.example,617-555-0100,617-555-0199
        Grace,Hopper,grace@example.org,,617-555-0101,
        Mary,Somerville,,mary@work.example,,
        ,,nameless@example.org,nameless@work.example,,
        CSV);

    // The second column of each kind is matched to the field of the others.
    expect($run->mapping)->toBe([0 => 'first_name', 1 => 'last_name', 2 => 'email', 3 => 'other_emails', 4 => 'phone', 5 => 'other_phones'])
        ->and($run->rows()->orderBy('row_number')->get()->map(fn (ImportRunRow $row): array => [$row->parsed['other_emails'] ?? null, $row->parsed['other_phones'] ?? null])->all())
        ->toBe([[true, true], [null, null], [null, null], [true, null]])
        // A row with a problem brings nothing over, so it leaves nothing behind.
        ->and(app(ImportRunService::class)->moreContactDetailsCount($run))->toBe(1);

    $run = runImport($run);
    $ada = Constituent::query()->where('first_name', 'Ada')->sole();

    expect($ada->emailAddresses()->pluck('email')->all())->toBe(['ada@example.org'])
        ->and($ada->phoneNumbers()->count())->toBe(1)
        ->and(Constituent::query()->where('first_name', 'Mary')->sole()->emailAddresses()->pluck('email')->all())->toBe(['mary@work.example'])
        ->and(app(ImportRunService::class)->moreContactDetailsCount($run))->toBe(1)
        ->and(app(ImportRunService::class)->moreContactDetailsCount(checkImport(ImportType::Gifts, "Donor ID,Amount,Date\nC-1,5,3/15/2024\n")))->toBe(0);
});

it('imports the main email address and phone number, or the first of the others when the main one is blank', function (string $emails, string $phones, ?string $email, ?string $phone, bool $hasMore) {
    $run = runImport(checkImport(ImportType::Constituents, "First Name,Last Name,Email,Email 2,Home Phone,Mobile\nAda,Lovelace,{$emails},{$phones}\n"));
    $ada = Constituent::query()->sole();

    expect($ada->emailAddresses()->pluck('email')->all())->toBe($email === null ? [] : [$email])
        ->and($ada->phoneNumbers()->pluck('number')->all())->toBe($phone === null ? [] : [$phone])
        ->and(app(ImportRunService::class)->moreContactDetailsCount($run))->toBe($hasMore ? 1 : 0);
})->with([
    'both filled: the main one, and counted' => ['ada@example.org,ada@work.example', '617-555-0100,617-555-0199', 'ada@example.org', '617-555-0100', true],
    'the main one blank: the other, and not counted' => [',ada@work.example', ',617-555-0199', 'ada@work.example', '617-555-0199', false],
    'both blank' => [',', ',', null, null, false],
    'only the email has another' => ['ada@example.org,ada@work.example', '617-555-0100,', 'ada@example.org', '617-555-0100', true],
    'the same address and number twice, written differently' => ['Ada@Example.org,ada@example.ORG', '617-555-0100,(617) 555-0100', 'ada@example.org', '617-555-0100', false],
    'several others in one value, the main one blank' => [',"ada@work.example, ada@home.example"', ',"617-555-0199; 617-555-0198"', 'ada@work.example', '617-555-0199', true],
    'the main one blank, and the others the same' => [',"ada@work.example; ADA@work.example"', ',', 'ada@work.example', null, false],
]);

it('reads the other email address it would import as it reads the main one', function () {
    $run = checkImport(ImportType::Constituents, "First Name,Last Name,Email,Email 2\nAda,Lovelace,,ada at work\n");

    expect(importRows($run))->toBe([2 => ['issue', '"ada at work" is not an email address.']]);
});

it('imports the email address and phone number whose column names them most plainly, wherever that column stands', function (string $headers, array $mapping) {
    $run = runImport(checkImport(ImportType::Constituents, "{$headers}\nAda,Lovelace,ada@work.example,ada@example.org,617-555-0199,617-555-0100\n"));
    $ada = Constituent::query()->sole();

    expect($run->mapping)->toBe($mapping)
        ->and($ada->emailAddresses()->pluck('email')->all())->toBe(['ada@example.org'])
        ->and($ada->phoneNumbers()->sole()->number)->toBe('617-555-0100')
        ->and(app(ImportRunService::class)->moreContactDetailsCount($run))->toBe(1);
})->with([
    'the plain column after the other' => [
        'First Name,Last Name,Work Email,Email,Work Phone,Phone',
        [0 => 'first_name', 1 => 'last_name', 2 => 'other_emails', 3 => 'email', 4 => 'other_phones', 5 => 'phone'],
    ],
    'the plain column after the other, in other words' => [
        'First Name,Last Name,Work Email,Email Address,Mobile,Home Phone',
        [0 => 'first_name', 1 => 'last_name', 2 => 'other_emails', 3 => 'email', 4 => 'other_phones', 5 => 'phone'],
    ],
]);

it('treats a row that repeats an earlier row of the file as already on file', function () {
    $run = checkImport(ImportType::Constituents, <<<'CSV'
        First Name,Last Name,Email,Phone
        Ada,Lovelace,ada@example.org,
        Grace,Hopper,grace@example.org,
        ada,lovelace,ADA@example.org,541-555-0101
        CSV);

    expect(importRows($run))->toBe([2 => ['new', null], 3 => ['new', null], 4 => ['match', 'The same as row 2 of this file.']]);

    $run = runImport($run, DuplicatePolicy::UpdateBlanks);

    expect(importRows($run)[4])->toBe(['updated', 'Added to Ada Lovelace: phone.'])
        ->and(Constituent::query()->count())->toBe(2);
});

const LOOKS_LIKE = ' Comes in as a record of its own. Compare the two after the import, and merge them if they are one.';

it('brings in two records a file numbers apart as two, however alike they are', function (string $csv, string $by, string $name, DuplicatePolicy $policy) {
    $run = checkImport(ImportType::Constituents, $csv);

    expect($run->only(['new_count', 'match_count']))->toBe(['new_count' => 2, 'match_count' => 0])
        ->and(importRows($run))->toBe([2 => ['new', null], 3 => ['new', 'Looks like row 2 of this file, which has another legacy ID.'.LOOKS_LIKE]]);

    $run = runImport($run, $policy);

    expect(importRows($run))->toBe([
        2 => ['created', "Imported as {$name}."],
        3 => ['created', "Imported as {$name}. Looks like {$name}, who has the same {$by} and another legacy ID. Compare the two, and merge them if they are one."],
    ])
        ->and(Constituent::query()->count())->toBe(2)
        ->and(ExternalReference::query()->where('referenceable_type', 'constituent')->orderBy('external_id')->pluck('external_id', 'referenceable_id')->all())
        ->toBe([$run->rows()->where('row_number', 2)->sole()->constituent_id => 'C-1', $run->rows()->where('row_number', 3)->sole()->constituent_id => 'C-2'])
        ->and(PhoneNumber::query()->orderBy('number')->pluck('number')->all())->toBe(['541-555-0101', '541-555-0102']);
})->with([
    'two people of one name in one postal code' => [
        "Donor ID,First Name,Last Name,Phone,Address,Zip\nC-1,Olga,Fairbanks,541-555-0101,12 Fir Lane,97477\nC-2,Olga,Fairbanks,541-555-0102,40 Oak Street,97477\n",
        'name and postal code',
        'Olga Fairbanks',
    ],
    'two people of one name who share an email address' => [
        "Donor ID,First Name,Last Name,Email,Phone\nC-1,Olga,Fairbanks,olga@example.org,541-555-0101\nC-2,Olga,Fairbanks,olga@example.org,541-555-0102\n",
        'email and name',
        'Olga Fairbanks',
    ],
    'two organizations of one name' => [
        "Donor ID,Organization,Phone,Address,Zip\nC-1,First Community Church,541-555-0101,1 Main Street,97477\nC-2,First Community Church,541-555-0102,8 High Street,97401\n",
        'name',
        'First Community Church',
    ],
])->with([
    'skipping what is on file' => [DuplicatePolicy::Skip],
    'filling in what is blank' => [DuplicatePolicy::UpdateBlanks],
    'creating new records' => [DuplicatePolicy::CreateNew],
]);

it('does not take a row with an ID of its own for a record that has another from an earlier file', function () {
    $onFile = personOnFile('Olga', 'Fairbanks', postalCode: '97477');
    $onFile->externalReferences()->create(['source' => 'legacy_import', 'external_id' => 'C-1']);
    buildMatchKeys();

    $run = checkImport(ImportType::Constituents, "Donor ID,First Name,Last Name,Address,Zip\nC-2,Olga,Fairbanks,40 Oak Street,97477\n");

    expect(importRows($run))->toBe([2 => ['new', 'Looks like Olga Fairbanks, who is on file with the same name and postal code and another legacy ID.'.LOOKS_LIKE]])
        ->and($run->rows()->sole()->constituent_id)->toBeNull();

    $run = runImport($run);

    expect(Constituent::query()->count())->toBe(2)
        ->and($onFile->externalReferences()->pluck('external_id')->all())->toBe(['C-1'])
        ->and($run->rows()->sole()->constituent_id)->not->toBe($onFile->id);
});

it('still takes a row with an ID for a record that has none from its file', function (Closure $numbered) {
    $onFile = personOnFile('Olga', 'Fairbanks', postalCode: '97477');
    $numbered($onFile);
    buildMatchKeys();

    $run = checkImport(ImportType::Constituents, "Donor ID,First Name,Last Name,Address,Zip\nC-2,Olga,Fairbanks,40 Oak Street,97477\n");

    expect(importRows($run))->toBe([2 => ['match', 'Already on file as Olga Fairbanks, with the same name and postal code.']]);

    runImport($run);

    expect(Constituent::query()->count())->toBe(1)
        ->and($onFile->externalReferences()->where('source', 'legacy_import')->pluck('external_id')->all())->toBe(['C-2']);
})->with([
    'a record entered by hand' => [fn () => fn (Constituent $onFile) => null],
    'a record another system numbered' => [fn () => fn (Constituent $onFile) => $onFile->externalReferences()->create(['source' => 'legacy_import:northwind', 'external_id' => 'C-1'])],
]);

it('takes one row for a record entered by hand, and brings in the next that looks like it as a record of its own', function (DuplicatePolicy $policy, int $constituents, array $ids) {
    $onFile = personOnFile('Olga', 'Fairbanks', postalCode: '97477');
    buildMatchKeys();

    $run = checkImport(ImportType::Constituents, "Donor ID,First Name,Last Name,Address,Zip\nC-1,Olga,Fairbanks,12 Fir Lane,97477\nC-2,Olga,Fairbanks,40 Oak Street,97477\n");

    expect(importRows($run))->toBe([
        2 => ['match', 'Already on file as Olga Fairbanks, with the same name and postal code.'],
        3 => ['new', 'Looks like Olga Fairbanks, who is on file with the same name and postal code. Row 2 of this file is taken for them and has another legacy ID.'.LOOKS_LIKE],
    ]);

    $run = runImport($run, $policy);

    expect(Constituent::query()->count())->toBe($constituents)
        ->and($onFile->externalReferences()->pluck('external_id')->all())->toBe($ids)
        ->and($run->only(['created_count', 'skipped_count']))->toBe(['created_count' => $constituents - 1, 'skipped_count' => 3 - $constituents]);
})->with([
    'skipping what is on file' => [DuplicatePolicy::Skip, 2, ['C-1']],
    'creating new records' => [DuplicatePolicy::CreateNew, 3, []],
]);

it('takes one numbered row for an earlier row that has no ID, and brings in the next as a record of its own', function () {
    $run = checkImport(ImportType::Constituents, "Donor ID,First Name,Last Name,Address,Zip\n,Olga,Fairbanks,12 Fir Lane,97477\nC-1,Olga,Fairbanks,12 Fir Lane,97477\nC-2,Olga,Fairbanks,40 Oak Street,97477\n,Olga,Fairbanks,12 Fir Lane,97477\n");

    expect(importRows($run))->toBe([
        2 => ['new', null],
        3 => ['match', 'The same as row 2 of this file.'],
        4 => ['new', 'Looks like row 2 of this file. Row 3 is taken for it and has another legacy ID.'.LOOKS_LIKE],
        5 => ['match', 'The same as row 2 of this file.'],
    ]);

    $run = runImport($run);
    $first = $run->rows()->where('row_number', 2)->sole()->constituent_id;

    expect($run->only(['created_count', 'skipped_count']))->toBe(['created_count' => 2, 'skipped_count' => 2])
        ->and(Constituent::query()->count())->toBe(2)
        ->and(ExternalReference::query()->where('referenceable_type', 'constituent')->orderBy('external_id')->pluck('external_id', 'referenceable_id')->all())
        ->toBe([$first => 'C-1', $run->rows()->where('row_number', 4)->sole()->constituent_id => 'C-2']);
});

it('takes a row that gives an earlier row\'s ID again as that row', function () {
    $run = checkImport(ImportType::Constituents, "Donor ID,First Name,Last Name,Address,Zip\nC-1,Olga,Fairbanks,12 Fir Lane,97477\nC-1,Olga,Fairbanks,12 Fir Lane,97477\n");

    expect(importRows($run))->toBe([2 => ['new', null], 3 => ['match', 'The same as row 2 of this file.']]);

    runImport($run);

    expect(Constituent::query()->count())->toBe(1);
});

it('imports a file once, however often it is uploaded', function (DuplicatePolicy $policy) {
    runImport(checkImport(ImportType::Constituents, PEOPLE_CSV));

    $again = checkImport(ImportType::Constituents, PEOPLE_CSV);

    expect($again->only(['new_count', 'match_count']))->toBe(['new_count' => 0, 'match_count' => 4]);

    $again = runImport($again, $policy);

    expect($again->only(['created_count', 'skipped_count']))->toBe(['created_count' => 0, 'skipped_count' => 4])
        ->and(Constituent::query()->count())->toBe(4)
        ->and(importRows($again)[2])->toBe([
            'skipped',
            $policy === DuplicatePolicy::Skip ? 'Already on file as Ada Lovelace.' : 'Legacy ID "C-1001" is already on file as Ada Lovelace.',
        ]);
})->with([
    'skipping duplicates' => [DuplicatePolicy::Skip],
    'creating new records' => [DuplicatePolicy::CreateNew],
]);

it('sets a row aside with the reason, in plain words', function (string $row, string $reason) {
    $run = checkImport(ImportType::Constituents, "First Name,Last Name,Organization,Type,Email,Address,City,Country,Do Not Email\n{$row}\nGrace,Hopper,,,,,,,\n");

    expect(importRows($run))->toBe([2 => ['issue', $reason], 3 => ['new', null]])
        ->and($run->only(['new_count', 'issue_count']))->toBe(['new_count' => 1, 'issue_count' => 1]);
})->with([
    'no name' => [',,,,ada@example.org,,,,', 'This row has no name.'],
    'two people in one row' => [
        'John & Jane,Smith,,,,,,,',
        'This row names two people. Give each person a row of their own, with the same household ID to keep them together. If it is an organization, say so in a type column.',
    ],
    'a household, and not one of its people' => [
        ',Vale Household,,Household,,,,,',
        'This row is a household, and names no person in it. A household is made with its people: give each person a row, with the same household ID to keep them together, and leave this one out.',
    ],
    'an email address that is not one' => ['Ada,Lovelace,,,ada at example,,,,', '"ada at example" is not an email address.'],
    'a type that is not one' => ['Ada,Lovelace,,Robot,,,,,', '"Robot" is not a type DonorOS knows. Use individual or organization.'],
    'an address with no street' => ['Ada,Lovelace,,,,,Springfield,,', 'The address has no street address. Add one, or leave the address columns out of the import.'],
    'a country that is not one' => ['Ada,Lovelace,,,,12 Analytical Way,Springfield,Atlantis,', '"Atlantis" is not a country DonorOS knows. Use a two-letter code, such as US or CA.'],
    'an answer that is not yes or no' => ['Ada,Lovelace,,,,,,,Sometimes', '"Sometimes" under Do not email is not yes or no.'],
    'two problems at once' => ['Ada,Lovelace,,,nope,,,,Sometimes', '"nope" is not an email address. "Sometimes" under Do not email is not yes or no.'],
    'more values than columns' => [
        'Ada,Lovelace,,,,12 Analytical Way,Springfield,US,No,extra',
        'This row has more values than the file has columns. A value with a comma in it may be missing its quotation marks.',
    ],
]);

it('reads a person whose record is kept as a household', function () {
    $run = checkImport(ImportType::Constituents, "First Name,Last Name,Type\nAda,Lovelace,Household\n,Household,Individual\n,Turing,Household\n");

    expect(importRows($run))->toBe([2 => ['new', null], 3 => ['new', null], 4 => ['new', null]]);
});

it('imports the rows that passed, and leaves the rest for the file of rows to fix', function () {
    $run = runImport(checkImport(ImportType::Constituents, <<<'CSV'
        First Name,Last Name,Email
        Ada,Lovelace,ada@example.org
        ,,nobody@example.org
        Grace,Hopper,grace at example
        Alan,Turing,alan@example.org
        CSV));

    expect($run->status)->toBe(ImportRunStatus::Finished)
        ->and($run->only(['created_count', 'issue_count', 'failed_count']))->toBe(['created_count' => 2, 'issue_count' => 2, 'failed_count' => 0])
        ->and(Constituent::query()->orderBy('id')->pluck('display_name')->all())->toBe(['Ada Lovelace', 'Alan Turing'])
        ->and(importRows($run)[3])->toBe(['issue', 'This row has no name.']);
});
