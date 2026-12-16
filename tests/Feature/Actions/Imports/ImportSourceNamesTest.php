<?php

declare(strict_types=1);

use App\Actions\Imports\StartImportAction;
use App\Enums\DuplicatePolicy;
use App\Enums\ImportType;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\ExternalReference;
use App\Models\Gift;
use App\Models\ImportRun;

/*
 * Each system's identifiers are kept under a name of their own, so a file
 * from one never finds, or is taken for, a record from another.
 */

beforeEach(fn () => defaultFund());

it('keeps an uploaded file\'s IDs under the name uploaded files share, unless told another', function () {
    $run = app(StartImportAction::class)->handle(ImportType::Constituents, 'donors.csv', "Donor ID,First Name,Last Name\n42,Ada,Lovelace\n");

    expect($run->refresh()->only(['source', 'reference_source']))->toBe(['source' => 'csv', 'reference_source' => 'legacy_import']);
});

it('refuses a name that legacy IDs cannot be kept under', function (string $source) {
    expect(fn () => app(StartImportAction::class)->handle(ImportType::Constituents, 'donors.csv', "First Name\nAda\n", null, $source))
        ->toThrow(InvariantViolationException::class, 'Choose where the IDs in this file come from.')
        ->and(ImportRun::query()->count())->toBe(0);
})->with(['stripe', 'legacy_import:', 'Legacy Import', '']);

it('imports the same ID from two systems as two records, and each system\'s again as none', function () {
    $csv = "Donor ID,First Name,Last Name,Email\n42,Ada,Lovelace,ada@example.org\n";

    runImport(checkImport(ImportType::Constituents, $csv), DuplicatePolicy::CreateNew);
    $second = runImport(checkImport(ImportType::Constituents, "Donor ID,First Name,Last Name\n42,Grace,Hopper\n", referenceSource: 'legacy_import:northwind'), DuplicatePolicy::CreateNew);
    $again = runImport(checkImport(ImportType::Constituents, "Donor ID,First Name,Last Name\n42,Grace,Hopper\n", referenceSource: 'legacy_import:northwind'), DuplicatePolicy::CreateNew);

    expect(importRows($second))->toBe([2 => ['created', 'Imported as Grace Hopper.']])
        ->and(importRows($again))->toBe([2 => ['skipped', 'Legacy ID "42" is already on file as Grace Hopper.']])
        ->and(Constituent::query()->count())->toBe(2)
        ->and(ExternalReference::query()->where('referenceable_type', 'constituent')->orderBy('id')->get()->map->only(['source', 'external_id'])->all())->toBe([
            ['source' => 'legacy_import', 'external_id' => '42'],
            ['source' => 'legacy_import:northwind', 'external_id' => '42'],
        ]);
});

it('finds the donor of a gift among the records of the gift\'s own system', function () {
    runImport(checkImport(ImportType::Constituents, "Donor ID,First Name,Last Name\n42,Ada,Lovelace\n"));
    runImport(checkImport(ImportType::Constituents, "Donor ID,First Name,Last Name\n42,Grace,Hopper\n", referenceSource: 'legacy_import:northwind'));

    $run = runImport(checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date\n42,G-1,100,3/15/2024\n", referenceSource: 'legacy_import:northwind'));
    $gift = Gift::query()->sole();

    expect(importRows($run))->toBe([2 => ['created', "Recorded as gift {$gift->id} from Grace Hopper."]])
        ->and($gift->externalReferences()->sole()->only(['source', 'external_id']))->toBe(['source' => 'legacy_import:northwind', 'external_id' => 'G-1']);
});

it('leaves a row\'s ID with the constituent it was taken for, so their gifts find them', function () {
    $ada = personOnFile('Ada', 'Lovelace', email: 'ada@example.org');

    $people = runImport(checkImport(ImportType::Constituents, "Donor ID,First Name,Last Name,Email\nC-7,Ada,Lovelace,ada@example.org\n"));
    $gifts = runImport(checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date\nC-7,G-1,100,3/15/2024\n"));

    expect(importRows($people))->toBe([2 => ['skipped', 'Already on file as Ada Lovelace.']])
        ->and($ada->externalReferences()->sole()->only(['source', 'external_id']))->toBe(['source' => 'legacy_import', 'external_id' => 'C-7'])
        ->and(array_column(importRows($gifts), 0))->toBe(['created'])
        ->and(Gift::query()->sole()->donor_id)->toBe($ada->id)
        ->and(Constituent::query()->count())->toBe(1);
});

it('leaves a row\'s ID with the gift it was taken for, and imports the row as nothing from then on', function () {
    $ada = personOnFile('Ada', 'Lovelace');
    $ada->externalReferences()->create(['source' => 'legacy_import', 'external_id' => 'C-7']);
    $gift = recordGift($ada, 10_000, giftDate: '2024-03-15');
    $csv = "Donor ID,Gift ID,Amount,Date\nC-7,G-1,100,3/15/2024\n";

    $first = runImport(checkImport(ImportType::Gifts, $csv));
    $again = checkImport(ImportType::Gifts, $csv);

    expect(importRows($first))->toBe([2 => ['skipped', "Already on file as gift {$gift->id}."]])
        ->and($gift->externalReferences()->sole()->external_id)->toBe('G-1')
        ->and(importRows($again))->toBe([2 => ['match', "Already on file as gift {$gift->id}, with the same legacy ID."]])
        // Asked to import every row as a new gift, the row is still the gift it was taken for.
        ->and(array_column(importRows(runImport($again, DuplicatePolicy::CreateNew)), 0))->toBe(['skipped'])
        ->and(Gift::query()->count())->toBe(1);
});

it('records two gifts of one amount on one day when their source numbers them apart', function () {
    $ada = personOnFile('Ada', 'Lovelace');
    $ada->externalReferences()->create(['source' => 'legacy_import', 'external_id' => 'C-7']);

    $run = runImport(checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date\nC-7,G-1,100,3/15/2024\nC-7,G-2,100,3/15/2024\n"));

    expect(array_column(importRows($run), 0))->toBe(['created', 'created'])
        ->and(Gift::query()->where('donor_id', $ada->id)->count())->toBe(2);
});
