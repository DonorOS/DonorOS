<?php

declare(strict_types=1);

use App\Enums\DuplicatePolicy;
use App\Enums\FundRestriction;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\ExternalReference;
use App\Models\Fund;
use App\Models\Gift;
use Tests\Fixtures\Extensions\RecordsWrites;

/*
 * A file of funds. Each row becomes a fund through `ManageFundsAction`, or
 * is taken for the fund on file it describes, which then answers to the
 * row's legacy ID.
 */

/**
 * The legacy IDs a fund goes by under a source.
 *
 * @return list<string>
 */
function fundIds(Fund $fund, string $source = 'legacy_import'): array
{
    return $fund->externalReferences()->where('source', $source)->orderBy('id')->pluck('external_id')->all();
}

beforeEach(function () {
    $this->general = defaultFund('General Operating Fund');
});

it('checks a file and writes to nothing but the import', function () {
    $written = RecordsWrites::during(fn () => $this->run = checkImport(ImportType::Funds, "Fund ID,Fund Name,Code\nF-1,Building Fund,BLDG\nF-2,Scholarships,SCH\n"));

    expect($this->run->status)->toBe(ImportRunStatus::Ready)
        ->and($this->run->only(['row_count', 'new_count', 'match_count', 'issue_count']))
        ->toBe(['row_count' => 2, 'new_count' => 2, 'match_count' => 0, 'issue_count' => 0])
        ->and(array_values(array_unique(array_diff($written, ['users']))))->toEqualCanonicalizing(['import_runs', 'import_run_rows', 'import_run_row_keys'])
        ->and(Fund::query()->count())->toBe(1);
});

it('imports each row as a fund', function () {
    $run = runImport(checkImport(ImportType::Funds, <<<'CSV'
        Fund ID,Fund Name,Fund Code,GL Account,Restriction,Description,Status
        F-1,Building   Fund,BLDG,4200,Temporarily Restricted,The new wing,Active
        F-2,Scholarships,,,,,
        F-3,Camp 2019,CAMP19,4310,Unrestricted,,Inactive
        CSV));

    $funds = Fund::query()->whereKeyNot($this->general->id)->orderBy('id')->get();

    expect($run->status)->toBe(ImportRunStatus::Finished)
        ->and($run->only(['created_count', 'skipped_count', 'failed_count']))->toBe(['created_count' => 3, 'skipped_count' => 0, 'failed_count' => 0])
        ->and($funds->map->only(['name', 'code', 'gl_code', 'restriction', 'description', 'is_public'])->all())->toBe([
            ['name' => 'Building Fund', 'code' => 'BLDG', 'gl_code' => '4200', 'restriction' => FundRestriction::Restricted, 'description' => 'The new wing', 'is_public' => false],
            ['name' => 'Scholarships', 'code' => null, 'gl_code' => null, 'restriction' => FundRestriction::Unrestricted, 'description' => null, 'is_public' => false],
            ['name' => 'Camp 2019', 'code' => 'CAMP19', 'gl_code' => '4310', 'restriction' => FundRestriction::Unrestricted, 'description' => null, 'is_public' => false],
        ])
        ->and($funds->map(fn (Fund $fund): bool => $fund->isArchived())->all())->toBe([false, false, true])
        ->and($funds->map(fn (Fund $fund): array => fundIds($fund))->all())->toBe([['F-1'], ['F-2'], ['F-3']])
        ->and($run->rows()->orderBy('row_number')->pluck('fund_id')->all())->toBe($funds->modelKeys())
        ->and(importRows($run)[2])->toBe(['created', 'Imported as Building Fund.']);
});

it('reads whether a fund is restricted, and whether it is still in use', function (string $restriction, string $archived, string $active, FundRestriction $expected, bool $isArchived) {
    runImport(checkImport(ImportType::Funds, "Name,Restricted,Archived,Active\nBuilding Fund,{$restriction},{$archived},{$active}\n"));

    $fund = Fund::query()->where('name', 'Building Fund')->sole();

    expect($fund->restriction)->toBe($expected)
        ->and($fund->isArchived())->toBe($isArchived);
})->with([
    'nothing said' => ['', '', '', FundRestriction::Unrestricted, false],
    'yes, and archived' => ['Yes', 'yes', '', FundRestriction::Restricted, true],
    'no, and not archived' => ['No', 'No', 'Yes', FundRestriction::Unrestricted, false],
    'a kind of restriction, and not in use' => ['Permanently restricted', '', 'No', FundRestriction::Restricted, true],
    'an endowment, and a word for out of use' => ['Endowment', 'Closed', '', FundRestriction::Restricted, true],
    'unrestricted, and a word for in use' => ['UNRESTRICTED', 'Open', 'Current', FundRestriction::Unrestricted, false],
]);

it('takes a row for the fund on file it describes, and changes nothing about that fund', function (string $row, string $by) {
    $building = Fund::factory()->create(['name' => 'Building Fund', 'code' => 'BLDG', 'gl_code' => '4200', 'description' => 'As it was']);
    ExternalReference::factory()->create(['referenceable_type' => 'fund', 'referenceable_id' => $building->id, 'source' => 'legacy_import', 'external_id' => 'F-1']);

    $run = checkImport(ImportType::Funds, "Fund ID,Name,Code,GL Code,Restriction,Description\n{$row}\n");

    expect(importRows($run))->toBe([2 => ['match', "Already on file as Building Fund, with the same {$by}."]])
        ->and($run->rows()->sole()->fund_id)->toBe($building->id);

    $run = runImport($run);

    expect($run->only(['created_count', 'skipped_count']))->toBe(['created_count' => 0, 'skipped_count' => 1])
        ->and(importRows($run))->toBe([2 => ['skipped', 'Already on file as Building Fund.']])
        ->and(Fund::query()->count())->toBe(2)
        ->and($building->refresh()->only(['name', 'code', 'gl_code', 'restriction', 'description']))
        ->toBe(['name' => 'Building Fund', 'code' => 'BLDG', 'gl_code' => '4200', 'restriction' => FundRestriction::Unrestricted, 'description' => 'As it was']);
})->with([
    'the same legacy ID, under another name' => ['F-1,Capital Projects,CAP,9000,Restricted,New words', 'legacy ID'],
    'the same code, whatever its case' => ['F-9,Capital Projects,bldg,9000,Restricted,New words', 'code'],
    'the same name, whatever its case' => [',building  fund,,,Restricted,New words', 'name'],
]);

it('leaves the legacy ID of a matched row with the fund, so that gifts which name it find the fund', function () {
    $building = Fund::factory()->create(['name' => 'Building Fund']);

    runImport(checkImport(ImportType::Funds, "Fund ID,Name\nF-77,Building Fund\n"));

    expect(fundIds($building))->toBe(['F-77']);
});

it('imports a fund that two rows describe once', function () {
    $run = checkImport(ImportType::Funds, "Fund ID,Name,Code\nF-1,Building Fund,BLDG\nF-2,Scholarships,SCH\nF-3,building fund,\nF-4,Capital,sch\n");

    expect(importRows($run))->toBe([
        2 => ['new', null],
        3 => ['new', null],
        4 => ['match', 'The same as row 2 of this file.'],
        5 => ['match', 'The same as row 3 of this file.'],
    ]);

    $run = runImport($run);
    $building = Fund::query()->where('name', 'Building Fund')->sole();

    expect($run->only(['created_count', 'skipped_count', 'failed_count']))->toBe(['created_count' => 2, 'skipped_count' => 2, 'failed_count' => 0])
        ->and(Fund::query()->count())->toBe(3)
        // Each ID the file gave the fund still finds it.
        ->and(fundIds($building))->toBe(['F-1', 'F-3'])
        ->and($run->rows()->where('row_number', 4)->sole()->fund_id)->toBe($building->id);
});

it('creates nothing when the same file is imported again', function () {
    $csv = "Fund ID,Name,Code\nF-1,Building Fund,BLDG\nF-2,Scholarships,SCH\n";

    runImport(checkImport(ImportType::Funds, $csv));
    $again = runImport(checkImport(ImportType::Funds, $csv));

    expect($again->only(['match_count', 'created_count', 'skipped_count']))->toBe(['match_count' => 2, 'created_count' => 0, 'skipped_count' => 2])
        ->and(Fund::query()->count())->toBe(3)
        ->and(ExternalReference::query()->where('referenceable_type', 'fund')->count())->toBe(2);
});

it('keeps the IDs of two systems apart', function () {
    runImport(checkImport(ImportType::Funds, "Fund ID,Name\n7,Building Fund\n", referenceSource: 'legacy_import:northwind'));
    $run = runImport(checkImport(ImportType::Funds, "Fund ID,Name\n7,Scholarships\n", referenceSource: 'legacy_import:contoso'));

    expect($run->created_count)->toBe(1)
        ->and(fundIds(Fund::query()->where('name', 'Building Fund')->sole(), 'legacy_import:northwind'))->toBe(['7'])
        ->and(fundIds(Fund::query()->where('name', 'Scholarships')->sole(), 'legacy_import:contoso'))->toBe(['7']);
});

it('sets aside a row it cannot read, in plain words, and imports the rest', function () {
    $longCode = str_repeat('X', 33);

    $run = checkImport(ImportType::Funds, <<<CSV
        Fund ID,Name,Code,Restriction,Archived
        F-1,,BLDG,,
        F-2,Scholarships,{$longCode},,
        F-3,Camp,,Sometimes,
        F-4,Capital,,,Perhaps
        F-5,Endowment,,,
        CSV);

    expect(importRows($run))->toBe([
        2 => ['issue', 'This row has no name.'],
        3 => ['issue', 'The code can be at most 32 characters.'],
        4 => ['issue', '"Sometimes" does not say whether the fund is restricted. Use restricted or unrestricted.'],
        5 => ['issue', '"Perhaps" under Archived is not yes or no.'],
        6 => ['new', null],
    ]);

    $run = runImport($run);

    expect($run->only(['created_count', 'issue_count']))->toBe(['created_count' => 1, 'issue_count' => 4])
        ->and(Fund::query()->whereKeyNot($this->general->id)->pluck('name')->all())->toBe(['Endowment']);
});

it('needs a column for the fund\'s name', function () {
    expect(fn () => checkImport(ImportType::Funds, "Fund ID,Code\nF-1,BLDG\n"))
        ->toThrow(InvariantViolationException::class, 'Match a column to the fund\'s name.');
});

it('offers no choice about a fund on file, which is used as it is', function () {
    $run = checkImport(ImportType::Funds, "Name\nBuilding Fund\n");

    expect(DuplicatePolicy::for(ImportType::Funds))->toBe([DuplicatePolicy::Skip])
        ->and(fn () => runImport($run, DuplicatePolicy::UpdateBlanks))->toThrow(InvariantViolationException::class);
});

describe('a gift that names its fund by legacy ID', function () {
    beforeEach(function () {
        $this->ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
        ExternalReference::factory()->create(['referenceable_type' => 'constituent', 'referenceable_id' => $this->ada->id, 'source' => 'legacy_import', 'external_id' => 'C-1001']);
    });

    it('goes to the fund that was imported under that ID', function () {
        runImport(checkImport(ImportType::Funds, "Fund ID,Name\n12,Building Fund\n13,Scholarships\n"));

        // The fund's name on the row is not asked: the ID says which fund.
        $run = runImport(checkImport(ImportType::Gifts, "Donor ID,Amount,Date,Fund ID,Fund\nC-1001,100,3/15/2024,12,Not a fund on file\nC-1001,50,3/16/2024,13,\nC-1001,25,3/17/2024,,\n"));

        expect($run->only(['created_count', 'issue_count', 'failed_count']))->toBe(['created_count' => 3, 'issue_count' => 0, 'failed_count' => 0])
            ->and(Gift::query()->orderBy('id')->get()->map(fn (Gift $gift): string => $gift->designations()->sole()->fund->name)->all())
            ->toBe(['Building Fund', 'Scholarships', 'General Operating Fund']);
    });

    it('is set aside when no fund has that ID under the file\'s source', function () {
        runImport(checkImport(ImportType::Funds, "Fund ID,Name\n12,Building Fund\n", referenceSource: 'legacy_import:northwind'));

        $run = checkImport(ImportType::Gifts, "Donor ID,Amount,Date,Fund ID\nC-1001,100,3/15/2024,12\n");

        expect(importRows($run))->toBe([2 => ['issue', 'No fund has the legacy ID "12". Import funds first, or correct the ID.']]);
    });

    it('fails, and says so, when the fund has lost that ID since the check', function () {
        runImport(checkImport(ImportType::Funds, "Fund ID,Name\n12,Building Fund\n"));
        $run = checkImport(ImportType::Gifts, "Donor ID,Amount,Date,Fund ID\nC-1001,100,3/15/2024,12\nC-1001,50,3/16/2024,\n");

        ExternalReference::query()->where('referenceable_type', 'fund')->delete();

        $run = runImport($run);
        $gift = Gift::query()->sole();

        expect(importRows($run))->toBe([
            2 => ['failed', 'The fund or campaign this row names is no longer on file. Check the file again.'],
            3 => ['created', "Recorded as gift {$gift->id} from Ada Lovelace."],
        ]);
    });
});
