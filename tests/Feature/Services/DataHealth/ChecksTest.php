<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\SoftCreditData;
use App\Enums\ConnectionType;
use App\Enums\HouseholdRole;
use App\Enums\PledgeStatus;
use App\Enums\SoftCreditType;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\ConstituentConnection;
use App\Models\EmailAddress;
use App\Models\Interaction;
use App\Models\PhoneNumber;
use App\Models\Pledge;
use App\Models\RecurringPlan;
use App\Services\DataHealth\Checks\CannotBeReceiptedCheck;
use App\Services\DataHealth\Checks\DeceasedWithOpenItemsCheck;
use App\Services\DataHealth\Checks\DormantCheck;
use App\Services\DataHealth\Checks\HouseholdRoleNotSetCheck;
use App\Services\DataHealth\Checks\IncompleteNameCheck;
use App\Services\DataHealth\Checks\LikelyDuplicatesCheck;
use App\Services\DataHealth\Checks\NoWayToReachCheck;
use App\Services\DataHealth\DataHealthCheck;
use App\Services\DataHealth\DataHealthService;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Support\Facades\DB;

/*
 * Who each check of the records on file lists, and who it leaves out.
 */

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
});

/**
 * The ids a check lists, in order, with its count beside them.
 *
 * @param  class-string<DataHealthCheck>  $check
 * @return array{ids: list<int>, count: int}
 */
function listedBy(string $check): array
{
    $check = app($check);

    return ['ids' => $check->query()->orderBy('constituents.id')->pluck('constituents.id')->all(), 'count' => $check->count()];
}

/**
 * A household of three, as an import leaves one it was told no roles for.
 *
 * @param  array<string, mixed>  $second
 * @param  array<string, mixed>  $third
 * @return array{Constituent, Constituent, Constituent}
 */
function importedHousehold(array $second = [], array $third = []): array
{
    $primary = Constituent::factory()->create();
    $household = $primary->household()->sole();
    $household->externalReferences()->create(['source' => 'legacy_import', 'external_id' => 'H-'.$household->id]);
    $member = fn (array $attributes): Constituent => Constituent::factory()->inHousehold($household, HouseholdRole::Other)->create($attributes);

    return [$primary, $member($second), $member($third)];
}

it('lists the people an import left in a household without a role, until someone in it is a spouse', function () {
    [, $second, $third] = importedHousehold();
    importedHousehold(second: ['household_role' => HouseholdRole::Spouse]);
    [, , $beside] = importedHousehold(second: ['household_role' => HouseholdRole::Child]);
    [, , $living] = importedHousehold(second: ['is_deceased' => true]);
    [, , $inUse] = importedHousehold(second: ['archived_at' => now()]);
    [$named] = importedHousehold();
    $named->household()->sole()->update(['has_custom_naming' => true]);

    // A household put together by hand: whoever did it chose the role.
    Constituent::factory()->inHousehold(Constituent::factory()->create()->household()->sole(), HouseholdRole::Other)->create();

    $ids = [$second->id, $third->id, $beside->id, $living->id, $inUse->id];

    expect(listedBy(HouseholdRoleNotSetCheck::class))->toBe(['ids' => $ids, 'count' => 5])
        ->and(app(HouseholdRoleNotSetCheck::class)->detail($second))->toBe($second->household()->sole()->name);

    $second->update(['household_role' => HouseholdRole::Spouse]);

    expect(listedBy(HouseholdRoleNotSetCheck::class)['ids'])->toBe([$beside->id, $living->id, $inUse->id]);
});

it('leaves out someone who is connected to another member of their household', function () {
    [$primary, $brother, $grown] = importedHousehold();
    ConstituentConnection::factory()->between($primary, $brother)->type(ConnectionType::Sibling)->create();
    ConstituentConnection::factory()->between($grown, $primary)->type(ConnectionType::ParentChild)->create();

    // Someone connected to a person elsewhere, or who only introduced another member, is still to be told apart.
    [$other, $second, $third] = importedHousehold();
    ConstituentConnection::factory()->between($second, Constituent::factory()->create())->type(ConnectionType::Sibling)->create();
    ConstituentConnection::factory()->between($third, $other)->type(ConnectionType::Introduction)->create();

    expect(listedBy(HouseholdRoleNotSetCheck::class))->toBe(['ids' => [$second->id, $third->id], 'count' => 2]);
});

it('lists the donors of this year whom a receipt could reach by neither email nor mail', function () {
    emailIsSetUp();
    $unreachable = Constituent::factory()->create();
    $refusesBoth = Constituent::factory()->create(['do_not_email' => true, 'do_not_mail' => true]);
    $emailed = Constituent::factory()->create();
    $mailed = Constituent::factory()->create();
    $gaveLastYear = Constituent::factory()->create();
    $archived = Constituent::factory()->archived()->create();
    $neverGave = Constituent::factory()->create();
    EmailAddress::factory()->primary()->create(['constituent_id' => $refusesBoth->id]);
    Address::factory()->primary()->create(['household_id' => $refusesBoth->household_id]);
    EmailAddress::factory()->primary()->create(['constituent_id' => $emailed->id]);
    Address::factory()->primary()->create(['household_id' => $mailed->household_id]);

    foreach ([$unreachable, $refusesBoth, $emailed, $mailed, $archived] as $donor) {
        recordGift($donor, 5_000, giftDate: '2026-04-01');
    }

    recordGift($gaveLastYear, 5_000, giftDate: '2025-04-01');

    $check = app(CannotBeReceiptedCheck::class);
    $listed = $check->query()->orderBy('constituents.id')->get();

    expect($listed->modelKeys())->toBe([$unreachable->id, $refusesBoth->id])
        ->and($check->count())->toBe(2)
        ->and($check->detail($listed[0]))->toBe('No email address, and no mailing address.')
        ->and($check->detail($listed[1]))->toBe('Do Not Email, and Do Not Mail.')
        ->and($neverGave->exists)->toBeTrue();
});

it('lists a donor with an email address and no mailing address until the installation sends email', function () {
    $donor = Constituent::factory()->create();
    EmailAddress::factory()->primary()->create(['constituent_id' => $donor->id]);
    recordGift($donor, 5_000, giftDate: '2026-04-01');
    $check = app(CannotBeReceiptedCheck::class);

    expect(listedBy(CannotBeReceiptedCheck::class))->toBe(['ids' => [$donor->id], 'count' => 1])
        ->and($check->detail($donor->fresh()))->toBe('DonorOS is not set up to send email, and no mailing address.');

    emailIsSetUp();

    expect(listedBy(CannotBeReceiptedCheck::class))->toBe(['ids' => [], 'count' => 0]);
});

it('lists the living constituents with no email address, phone number, or address', function () {
    $unreachable = Constituent::factory()->create();
    $organization = Constituent::factory()->organization()->create();
    $deceased = Constituent::factory()->deceased()->create();
    $archived = Constituent::factory()->archived()->create();
    $withEmail = Constituent::factory()->create();
    $withPhone = Constituent::factory()->create();
    $withOwnAddress = Constituent::factory()->create();
    [$withHouseholdAddress, $spouse] = couple();
    EmailAddress::factory()->create(['constituent_id' => $withEmail->id]);
    PhoneNumber::factory()->create(['constituent_id' => $withPhone->id]);
    Address::factory()->ownedBy($withOwnAddress)->create();
    Address::factory()->create(['household_id' => $withHouseholdAddress->household_id]);

    expect(listedBy(NoWayToReachCheck::class))->toBe(['ids' => [$unreachable->id, $organization->id], 'count' => 2])
        ->and([$deceased->exists, $archived->exists, $spouse->exists])->toBe([true, true, true]);
});

it('lists the people whose first or last name is missing', function () {
    $noLast = Constituent::factory()->create(['first_name' => 'Cher', 'last_name' => null]);
    $noFirst = Constituent::factory()->create(['first_name' => '', 'last_name' => 'Okafor']);
    Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    Constituent::factory()->organization()->create();
    Constituent::factory()->archived()->create(['first_name' => null, 'last_name' => 'Archived']);

    $check = app(IncompleteNameCheck::class);

    expect(listedBy(IncompleteNameCheck::class))->toBe(['ids' => [$noLast->id, $noFirst->id], 'count' => 2])
        ->and($check->detail($noLast))->toBe('No last name')
        ->and($check->detail($noFirst))->toBe('No first name');
});

it('lists the deceased who still have a recurring gift, a pledge being paid, or an open task', function () {
    $withPlan = Constituent::factory()->deceased()->create();
    $withPledge = Constituent::factory()->deceased()->create();
    $withTask = Constituent::factory()->deceased()->create();
    $archivedWithPlan = Constituent::factory()->deceased()->archived()->create();
    $settled = Constituent::factory()->deceased()->create();
    $living = Constituent::factory()->create();
    RecurringPlan::factory()->pastDue()->create(['constituent_id' => $withPlan->id]);
    RecurringPlan::factory()->create(['constituent_id' => $withPlan->id]);
    Pledge::factory()->create(['constituent_id' => $withPledge->id]);
    Interaction::factory()->task()->create(['constituent_id' => $withTask->id]);
    RecurringPlan::factory()->create(['constituent_id' => $archivedWithPlan->id]);
    RecurringPlan::factory()->canceled()->create(['constituent_id' => $settled->id]);
    RecurringPlan::factory()->failed()->create(['constituent_id' => $settled->id]);
    Pledge::factory()->status(PledgeStatus::Fulfilled)->create(['constituent_id' => $settled->id]);
    Interaction::factory()->task()->create(['constituent_id' => $settled->id, 'completed_at' => now()]);
    RecurringPlan::factory()->create(['constituent_id' => $living->id]);

    $check = app(DeceasedWithOpenItemsCheck::class);
    $listed = $check->query()->orderBy('constituents.id')->get();

    expect($listed->modelKeys())->toBe([$withPlan->id, $withPledge->id, $withTask->id, $archivedWithPlan->id])
        ->and($check->count())->toBe(4)
        ->and($check->detail($listed[0]))->toBe('2 recurring gifts')
        ->and($check->detail($listed[1]))->toBe('1 pledge')
        ->and($check->detail($listed[2]))->toBe('1 open task');
});

it('lists as dormant those that nothing has happened with for three years', function () {
    $old = ['created_at' => '2022-01-10 09:00:00'];
    $dormant = Constituent::factory()->create($old);
    $gaveLongAgo = Constituent::factory()->create($old);
    $recentlyAdded = Constituent::factory()->create(['created_at' => '2024-06-01 09:00:00']);
    $gaveRecently = Constituent::factory()->create($old);
    $softCredited = Constituent::factory()->create($old);
    $contacted = Constituent::factory()->create($old);
    $hasTask = Constituent::factory()->create($old);
    $hasPlan = Constituent::factory()->create($old);
    $hasPledge = Constituent::factory()->create($old);
    $archived = Constituent::factory()->archived()->create($old);
    $spouseOfDonor = Constituent::factory()->inHousehold($gaveRecently->household)->create($old);
    $householdContacted = Constituent::factory()->create($old);
    recordGift($gaveLongAgo, 5_000, giftDate: '2023-12-01');
    recordGift($gaveRecently, 5_000, giftDate: '2025-02-01', softCredits: [new SoftCreditData($softCredited, SoftCreditType::Solicitor, 5_000)]);
    Interaction::factory()->create(['constituent_id' => $contacted->id, 'occurred_at' => '2024-03-01 12:00:00']);
    Interaction::factory()->create(['constituent_id' => $dormant->id, 'occurred_at' => '2023-03-01 12:00:00']);
    Interaction::factory()->task()->create(['constituent_id' => $hasTask->id]);
    Interaction::factory()->aboutHousehold($householdContacted->household)->create(['occurred_at' => '2025-03-01 12:00:00']);
    RecurringPlan::factory()->create(['constituent_id' => $hasPlan->id]);
    Pledge::factory()->create(['constituent_id' => $hasPledge->id]);

    $check = app(DormantCheck::class);

    expect(listedBy(DormantCheck::class))->toBe(['ids' => [$dormant->id, $gaveLongAgo->id], 'count' => 2])
        ->and($check->detail($dormant->refresh()))->toBe('Added Jan 10, 2022')
        ->and([$recentlyAdded->exists, $archived->exists, $spouseOfDonor->exists])->toBe([true, true, true]);
});

it('counts likely duplicates in pairs, and lists the records in them', function () {
    $first = personOnFile('Elena', 'Morales', email: 'elena@example.org');
    $second = personOnFile('Elena', 'Morales', email: 'elena@example.org');
    $third = personOnFile('Elena', 'Morales', email: 'elena@example.org');
    personOnFile('Marco', 'Diaz', email: 'family@example.org');
    personOnFile('Rosa', 'Diaz', email: 'family@example.org');
    buildMatchKeys();

    // Three records that are one person are three pairs to review.
    expect(listedBy(LikelyDuplicatesCheck::class))->toBe(['ids' => [$first->id, $second->id, $third->id], 'count' => 3]);
});

it('gives every check a key of its own, a name, and a sentence', function () {
    $checks = app(DataHealthService::class)->checks();
    $keys = array_map(fn (DataHealthCheck $check): string => $check->key(), $checks);

    expect($keys)->toBe(['likely-duplicates', 'cannot-be-receipted', 'deceased-with-open-items', 'no-way-to-reach', 'household-role-not-set', 'incomplete-name', 'dormant'])
        ->and(app(DataHealthService::class)->find('dormant'))->toBeInstanceOf(DormantCheck::class)
        ->and(app(DataHealthService::class)->find('nothing'))->toBeNull();

    foreach ($checks as $check) {
        expect($check->label())->not->toBe('')
            ->and($check->description())->toEndWith('.');
    }
});

it('summarizes what every check found, and says while duplicates are still being compared', function () {
    Constituent::factory()->create(['first_name' => 'Cher', 'last_name' => null]);
    $health = app(DataHealthService::class);

    $summary = collect($health->summary())->pluck('count', 'key')->all();

    expect($summary)->toBe(['likely-duplicates' => 0, 'cannot-be-receipted' => 0, 'deceased-with-open-items' => 0, 'no-way-to-reach' => 1, 'household-role-not-set' => 0, 'incomplete-name' => 1, 'dormant' => 0])
        ->and($health->isChecking())->toBeTrue();

    organizationReadyForReceipts();

    expect($health->isChecking())->toBeFalse();
});

it('counts with one statement however many records a check finds', function (string $check) {
    Constituent::factory()->count(3)->create(['first_name' => 'Cher', 'last_name' => null, 'created_at' => '2022-01-10 09:00:00']);
    // The organization's settings are read once for a request, and are not part of a check.
    app(OrganizationSettingsService::class)->currency();

    DB::enableQueryLog();
    app($check)->count();
    $statements = DB::getQueryLog();
    DB::disableQueryLog();

    expect($statements)->toHaveCount(1);
})->with(DataHealthService::CHECKS);
