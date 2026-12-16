<?php

declare(strict_types=1);

use App\Actions\Imports\CheckImportRunAction;
use App\Actions\Imports\ConfirmImportAction;
use App\Actions\Imports\Data\ImportOptionsData;
use App\Actions\Imports\DiscardImportAction;
use App\Actions\Imports\ProcessImportRunAction;
use App\Actions\Imports\SaveImportMappingAction;
use App\Actions\Imports\StartImportAction;
use App\Enums\DuplicatePolicy;
use App\Enums\ImportDateOrder;
use App\Enums\ImportRowStatus;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Exceptions\InvariantViolationException;
use App\Jobs\CheckImportRun;
use App\Jobs\ProcessImportRun;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Household;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Models\User;
use App\Services\Imports\ImportRunService;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;

/*
 * An import from the upload to its outcome: staged, matched to fields,
 * checked, confirmed, and imported, each step refusing what comes out of
 * turn.
 */

const THREE_PEOPLE_CSV = "First Name,Last Name,Email\nAda,Lovelace,ada@example.org\nGrace,Hopper,grace@example.org\nAlan,Turing,alan@example.org\n";

beforeEach(fn () => defaultFund());

it('stages a file as it was uploaded and suggests a field for each column', function () {
    $user = User::factory()->create();

    $run = app(StartImportAction::class)->handle(
        ImportType::Constituents,
        '/tmp/uploads/Donors 2024.csv',
        "\u{FEFF}Fname,Surname,E-mail Address,Shoe Size\r\n  Ada ,Lovelace,ada@example.org,7\r\n\r\nGrace,Hopper,,\r\n",
        $user,
    );

    expect($run->only(['type', 'status', 'original_filename', 'headers', 'mapping', 'row_count', 'created_by']))->toBe([
        'type' => ImportType::Constituents,
        'status' => ImportRunStatus::Mapping,
        'original_filename' => 'Donors 2024.csv',
        'headers' => ['Fname', 'Surname', 'E-mail Address', 'Shoe Size'],
        'mapping' => [0 => 'first_name', 1 => 'last_name', 2 => 'email'],
        'row_count' => 2,
        'created_by' => $user->id,
    ])
        ->and($run->rows()->orderBy('row_number')->get()->map->only(['row_number', 'cells', 'status'])->all())->toBe([
            ['row_number' => 2, 'cells' => ['Ada', 'Lovelace', 'ada@example.org', '7'], 'status' => ImportRowStatus::Pending],
            ['row_number' => 4, 'cells' => ['Grace', 'Hopper', '', ''], 'status' => ImportRowStatus::Pending],
        ])
        ->and(Constituent::query()->count())->toBe(0);
});

it('refuses a file it cannot read, and stages nothing', function (string $contents, string $reason) {
    expect(fn () => app(StartImportAction::class)->handle(ImportType::Constituents, 'donors.csv', $contents))
        ->toThrow(InvariantViolationException::class, $reason)
        ->and(ImportRun::query()->count())->toBe(0);
})->with([
    'an empty file' => ['', 'This file is empty.'],
    'a header and no rows' => ["First Name,Last Name\n", 'This file has a header row and nothing below it.'],
    'a workbook saved with the wrong name' => [
        "PK\x03\x04\x14\x00\x06\x00",
        'This looks like a spreadsheet workbook. Save it as CSV from your spreadsheet program, and upload that file.',
    ],
]);

it('reads the order of day and month from the dates in a gift file', function (string $dates, ImportDateOrder $order) {
    $run = app(StartImportAction::class)->handle(ImportType::Gifts, 'gifts.csv', "Donor ID,Amount,Date\n{$dates}");

    expect($run->dateOrder())->toBe($order);
})->with([
    'a day that cannot be a month' => ["C-1,10,13/02/2024\nC-1,10,01/02/2024\n", ImportDateOrder::DayFirst],
    'a month, then a day that cannot be one' => ["C-1,10,02/13/2024\n", ImportDateOrder::MonthFirst],
    'dates that fit either order' => ["C-1,10,02/03/2024\n", ImportDateOrder::MonthFirst],
]);

it('starts a corrected file from the choices made for it the first time', function () {
    $annual = Fund::factory()->create(['name' => 'Annual Fund']);
    $csv = "Constituent,Sum,When,Reference\nC-1,10,3/15/2024,A-1\n";

    $first = app(StartImportAction::class)->handle(ImportType::Gifts, 'gifts.csv', $csv);

    expect($first->mapping)->toBe([3 => 'check_number']);

    app(SaveImportMappingAction::class)->handle(
        $first,
        [0 => 'constituent_legacy_id', 1 => 'amount', 2 => 'gift_date', 3 => 'legacy_gift_id'],
        new ImportOptionsData(dateOrder: ImportDateOrder::DayFirst, defaultFund: $annual, markAcknowledged: false),
    );

    $second = app(StartImportAction::class)->handle(ImportType::Gifts, 'gifts-fixed.csv', $csv);
    $other = app(StartImportAction::class)->handle(ImportType::Gifts, 'other.csv', "Constituent,Sum,When\nC-1,10,3/15/2024\n");

    expect($second->mapping)->toBe([0 => 'constituent_legacy_id', 1 => 'amount', 2 => 'gift_date', 3 => 'legacy_gift_id'])
        ->and($second->options)->toMatchArray(['date_order' => 'dmy', 'default_fund_id' => $annual->id, 'mark_acknowledged' => false])
        ->and($other->mapping)->toBe([]);
});

it('refuses a matching of columns that cannot be imported', function (ImportType $type, string $csv, array $mapping, string $reason) {
    $run = app(StartImportAction::class)->handle($type, 'import.csv', $csv);

    expect(fn () => app(SaveImportMappingAction::class)->handle($run, $mapping, new ImportOptionsData))
        ->toThrow(InvariantViolationException::class, $reason)
        ->and($run->refresh()->status)->toBe(ImportRunStatus::Mapping);
})->with([
    'no name' => [ImportType::Constituents, THREE_PEOPLE_CSV, [2 => 'email'], 'Match a column to a name: first name, last name, full name, or organization name.'],
    'one field for two columns' => [ImportType::Constituents, THREE_PEOPLE_CSV, [0 => 'first_name', 1 => 'first_name'], 'First name is matched to 2 columns. Match it to one, and ignore the others.'],
    'a field of the other kind of import' => [ImportType::Constituents, THREE_PEOPLE_CSV, [0 => 'first_name', 1 => 'amount'], 'Choose a field from the list for each column.'],
    'a column the file does not have' => [ImportType::Constituents, THREE_PEOPLE_CSV, [0 => 'first_name', 9 => 'last_name'], 'Choose a field from the list for each column.'],
    'no amount' => [ImportType::Gifts, "A,B,C\n1,2,3\n", [0 => 'constituent_legacy_id', 2 => 'gift_date'], 'Match a column to the gift amount.'],
    'no gift date' => [ImportType::Gifts, "A,B,C\n1,2,3\n", [0 => 'constituent_legacy_id', 1 => 'amount'], 'Match a column to the gift date.'],
    'no donor' => [ImportType::Gifts, "A,B,C\n1,2,3\n", [1 => 'amount', 2 => 'gift_date'], 'Match a column that says who gave: the constituent\'s legacy ID, or their email address.'],
]);

it('refuses an archived fund for the rows that name none', function () {
    $archived = Fund::factory()->archived()->create(['name' => 'Old Fund']);
    $run = app(StartImportAction::class)->handle(ImportType::Gifts, 'gifts.csv', "Donor ID,Amount,Date\nC-1,10,3/15/2024\n");

    expect(fn () => app(SaveImportMappingAction::class)->handle($run, $run->mapping, new ImportOptionsData(defaultFund: $archived)))
        ->toThrow(InvariantViolationException::class, 'Old Fund is archived. Choose a fund that is in use.');
});

it('checks the file again when its columns are matched differently', function () {
    $run = checkImport(ImportType::Constituents, "First Name,Last Name,Email\nAda,Lovelace,not an address\n");

    expect($run->only(['new_count', 'issue_count']))->toBe(['new_count' => 0, 'issue_count' => 1]);

    $run = app(SaveImportMappingAction::class)->reopen($run);

    expect($run->status)->toBe(ImportRunStatus::Mapping);

    $run = app(SaveImportMappingAction::class)->handle($run, [0 => 'first_name', 1 => 'last_name'], new ImportOptionsData)->refresh();

    expect($run->status)->toBe(ImportRunStatus::Ready)
        ->and($run->only(['new_count', 'issue_count']))->toBe(['new_count' => 1, 'issue_count' => 0])
        ->and(importRows($run))->toBe([2 => ['new', null]]);
});

it('sends the check and the import to the queue', function () {
    Queue::fake();

    $run = app(StartImportAction::class)->handle(ImportType::Constituents, 'people.csv', THREE_PEOPLE_CSV);
    $run = app(SaveImportMappingAction::class)->handle($run, $run->mapping, new ImportOptionsData);

    expect($run->status)->toBe(ImportRunStatus::Checking);
    Queue::assertPushed(CheckImportRun::class, fn (CheckImportRun $job): bool => $job->run->is($run));

    $run = app(CheckImportRunAction::class)->handle($run);
    $run = app(ConfirmImportAction::class)->handle($run, DuplicatePolicy::Skip);

    expect($run->only(['status', 'duplicate_policy']))->toBe(['status' => ImportRunStatus::Importing, 'duplicate_policy' => DuplicatePolicy::Skip])
        ->and($run->started_at)->not->toBeNull()
        ->and(Constituent::query()->count())->toBe(0);
    Queue::assertPushed(ProcessImportRun::class, fn (ProcessImportRun $job): bool => $job->run->is($run));
});

it('refuses a step that comes out of turn', function (Closure $step, string $reason) {
    Queue::fake();

    $checking = app(StartImportAction::class)->handle(ImportType::Constituents, 'people.csv', THREE_PEOPLE_CSV);
    $checking = app(SaveImportMappingAction::class)->handle($checking, $checking->mapping, new ImportOptionsData);

    $importing = app(StartImportAction::class)->handle(ImportType::Constituents, 'people.csv', THREE_PEOPLE_CSV);
    $importing = app(CheckImportRunAction::class)->handle(app(SaveImportMappingAction::class)->handle($importing, $importing->mapping, new ImportOptionsData));
    $importing = app(ConfirmImportAction::class)->handle($importing, DuplicatePolicy::Skip);

    expect(fn () => $step($checking, $importing))->toThrow(InvariantViolationException::class, $reason);
})->with([
    'matching columns during the check' => [
        fn (ImportRun $checking) => app(SaveImportMappingAction::class)->handle($checking, $checking->mapping, new ImportOptionsData),
        'This file is being checked. Wait for the check to finish.',
    ],
    'starting an import that has not been checked' => [
        fn (ImportRun $checking) => app(ConfirmImportAction::class)->handle($checking, DuplicatePolicy::Skip),
        'This import is not waiting to be started.',
    ],
    'discarding during the check' => [
        fn (ImportRun $checking) => app(DiscardImportAction::class)->handle($checking),
        'This file is being checked. Wait for the check to finish.',
    ],
    'matching columns once the import has started' => [
        fn (ImportRun $checking, ImportRun $importing) => app(SaveImportMappingAction::class)->reopen($importing),
        'This import has already started, so its columns can no longer be changed.',
    ],
    'starting an import twice' => [
        fn (ImportRun $checking, ImportRun $importing) => app(ConfirmImportAction::class)->handle($importing, DuplicatePolicy::Skip),
        'This import is not waiting to be started.',
    ],
    'discarding an import that has started' => [
        fn (ImportRun $checking, ImportRun $importing) => app(DiscardImportAction::class)->handle($importing),
        'This import has already started, so it cannot be discarded.',
    ],
    'continuing an import that has not stopped' => [
        fn (ImportRun $checking, ImportRun $importing) => app(ConfirmImportAction::class)->resume($importing),
        'This import has not stopped.',
    ],
]);

it('refuses to start an import with nothing to import', function () {
    $run = checkImport(ImportType::Constituents, "First Name,Last Name,Email\n,,nobody@example.org\n");

    expect(fn () => app(ConfirmImportAction::class)->handle($run, DuplicatePolicy::Skip))
        ->toThrow(InvariantViolationException::class, 'No row passed the check, so there is nothing to import.');
});

it('discards an import that has not started, and keeps it in the history', function () {
    $run = checkImport(ImportType::Constituents, THREE_PEOPLE_CSV);

    $run = app(DiscardImportAction::class)->handle($run);

    expect($run->status)->toBe(ImportRunStatus::Canceled)
        ->and($run->finished_at)->not->toBeNull()
        ->and(ImportRunRow::query()->count())->toBe(0)
        ->and(ImportRun::query()->count())->toBe(1)
        ->and(Constituent::query()->count())->toBe(0);
});

it('puts a check that stopped back where it can be asked for again', function () {
    Queue::fake();
    $run = app(StartImportAction::class)->handle(ImportType::Constituents, 'people.csv', THREE_PEOPLE_CSV);
    $run = app(SaveImportMappingAction::class)->handle($run, $run->mapping, new ImportOptionsData);

    (new CheckImportRun($run))->failed(null);

    expect($run->refresh()->only(['status', 'failure_reason']))->toBe([
        'status' => ImportRunStatus::Mapping,
        'failure_reason' => 'The check stopped before it finished. Nothing was imported. Check the file again.',
    ]);
});

it('continues an import that stopped, without importing a row twice', function () {
    Queue::fake();
    $run = app(StartImportAction::class)->handle(ImportType::Constituents, 'people.csv', THREE_PEOPLE_CSV);
    $run = app(CheckImportRunAction::class)->handle(app(SaveImportMappingAction::class)->handle($run, $run->mapping, new ImportOptionsData));
    $run = app(ConfirmImportAction::class)->handle($run, DuplicatePolicy::CreateNew);

    // The worker imported the first row, and was lost before the second.
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $run->rows()->where('row_number', 2)->update(['status' => 'created', 'constituent_id' => $ada->id, 'message' => 'Imported as Ada Lovelace.']);
    (new ProcessImportRun($run))->failed(null);

    expect($run->refresh()->only(['status', 'failure_reason', 'created_count', 'processed_count']))->toBe([
        'status' => ImportRunStatus::Failed,
        'failure_reason' => 'The import stopped before it finished. The rows already imported are kept. Continue the import to bring in the rest.',
        'created_count' => 1,
        'processed_count' => 1,
    ]);

    $run = app(ConfirmImportAction::class)->resume($run);

    expect($run->only(['status', 'failure_reason']))->toBe(['status' => ImportRunStatus::Importing, 'failure_reason' => null]);
    Queue::assertPushed(ProcessImportRun::class, 2);

    $run = app(ProcessImportRunAction::class)->handle($run);

    expect($run->only(['status', 'created_count', 'processed_count']))->toBe(['status' => ImportRunStatus::Finished, 'created_count' => 3, 'processed_count' => 3])
        ->and(Constituent::query()->orderBy('id')->pluck('display_name')->all())->toBe(['Ada Lovelace', 'Grace Hopper', 'Alan Turing']);
});

it('checks a long file a slice at a time, and still knows the rows before', function (ImportType $type, string $csv, array $lastRow) {
    importedDonor('C-1001');
    Queue::fake();
    $run = app(StartImportAction::class)->handle($type, 'long.csv', $csv);
    $run = app(SaveImportMappingAction::class)->handle($run, $run->mapping, ImportOptionsData::fromArray($run->options));

    (new CheckImportRun($run, 2))->handle(app(CheckImportRunAction::class));

    expect($run->refresh()->only(['status', 'processed_count', 'new_count']))->toBe(['status' => ImportRunStatus::Checking, 'processed_count' => 2, 'new_count' => 2])
        ->and(array_column(importRows($run), 0))->toBe(['new', 'new', 'pending']);
    Queue::assertPushed(CheckImportRun::class, 2);
    Queue::assertPushed(CheckImportRun::class, fn (CheckImportRun $job): bool => $job->run->is($run) && $job->rows === 2);

    (new CheckImportRun($run, 2))->handle(app(CheckImportRunAction::class));

    expect($run->refresh()->only(['status', 'processed_count']))->toBe(['status' => ImportRunStatus::Ready, 'processed_count' => 3])
        ->and(importRows($run)[4])->toBe($lastRow);
    Queue::assertPushed(CheckImportRun::class, 2);
})->with([
    'a person named twice' => [
        ImportType::Constituents,
        "First Name,Last Name,Email\nAda,Lovelace,ada@example.org\nGrace,Hopper,grace@example.org\nAda,Lovelace,ada@example.org\n",
        ['match', 'The same as row 2 of this file.'],
    ],
    'a gift ID used twice' => [
        ImportType::Gifts,
        "Donor ID,Gift ID,Amount,Date\nC-1001,G-1,25,3/1/2024\nC-1001,G-2,50,3/2/2024\nC-1001,G-1,75,3/3/2024\n",
        ['issue', 'Gift ID "G-1" is also on row 2, with a different gift date. Rows that share a gift ID are the parts of one gift, and agree on its donor, date, and payment method.'],
    ],
    'a fund named twice' => [
        ImportType::Funds,
        "Fund Name\nBuilding\nCamp\nBUILDING\n",
        ['match', 'The same as row 2 of this file.'],
    ],
    'a campaign that is part of one on an earlier row' => [
        ImportType::Campaigns,
        "Campaign,Part Of\nAnnual Fund,\nGala,\nSpring Appeal,annual fund\n",
        ['new', null],
    ],
]);

it('imports a long file a slice at a time, each job queueing the next', function () {
    $run = checkImport(ImportType::Constituents, THREE_PEOPLE_CSV);
    Queue::fake();
    $run = app(ConfirmImportAction::class)->handle($run, DuplicatePolicy::Skip);

    (new ProcessImportRun($run, 2))->handle(app(ProcessImportRunAction::class));

    expect($run->refresh()->only(['status', 'created_count', 'processed_count']))->toBe(['status' => ImportRunStatus::Importing, 'created_count' => 2, 'processed_count' => 2])
        ->and(array_column(importRows($run), 0))->toBe(['created', 'created', 'new']);
    Queue::assertPushed(ProcessImportRun::class, 2);
    Queue::assertPushed(ProcessImportRun::class, fn (ProcessImportRun $job): bool => $job->run->is($run) && $job->rows === 2);

    (new ProcessImportRun($run, 2))->handle(app(ProcessImportRunAction::class));

    expect($run->refresh()->only(['status', 'created_count', 'processed_count']))->toBe(['status' => ImportRunStatus::Finished, 'created_count' => 3, 'processed_count' => 3])
        ->and(Constituent::query()->orderBy('id')->pluck('display_name')->all())->toBe(['Ada Lovelace', 'Grace Hopper', 'Alan Turing']);
    Queue::assertPushed(ProcessImportRun::class, 2);
});

it('passes over a row that another worker imported in the meantime', function () {
    $run = checkImport(ImportType::Constituents, THREE_PEOPLE_CSV);

    // While the first row is imported here, another worker imports the second.
    $taken = false;
    Constituent::created(function () use ($run, &$taken): void {
        if (! $taken) {
            $taken = true;
            $run->rows()->where('row_number', 3)->update(['status' => 'created', 'message' => 'Imported as Grace Hopper.']);
        }
    });

    $run = runImport($run);

    expect(Constituent::query()->orderBy('id')->pluck('display_name')->all())->toBe(['Ada Lovelace', 'Alan Turing'])
        ->and(importRows($run)[3])->toBe(['created', 'Imported as Grace Hopper.'])
        ->and($run->only(['status', 'created_count']))->toBe(['status' => ImportRunStatus::Finished, 'created_count' => 3]);
});

it('keeps a row\'s record only when what became of the row is saved with it', function () {
    Exceptions::fake();
    $run = checkImport(ImportType::Constituents, THREE_PEOPLE_CSV);

    // The second row is imported, and its outcome cannot be written.
    ImportRunRow::saving(function (ImportRunRow $row): void {
        if ($row->row_number === 3) {
            throw new RuntimeException('The row could not be saved.');
        }
    });

    $run = runImport($run);

    expect(importRows($run)[3])->toBe(['failed', 'Something unexpected kept this row from being imported. Nothing was saved for it.'])
        ->and(Constituent::query()->orderBy('id')->pluck('display_name')->all())->toBe(['Ada Lovelace', 'Alan Turing'])
        ->and(Household::query()->count())->toBe(2)
        ->and($run->only(['status', 'created_count', 'failed_count']))->toBe(['status' => ImportRunStatus::Finished, 'created_count' => 2, 'failed_count' => 1]);
    Exceptions::assertReportedCount(1);
});

it('leaves a run alone when its job arrives out of turn', function () {
    $run = runImport(checkImport(ImportType::Constituents, THREE_PEOPLE_CSV));

    app(CheckImportRunAction::class)->handle($run);
    app(ProcessImportRunAction::class)->handle($run);
    app(ProcessImportRunAction::class)->fail($run, 'Stopped.');

    expect($run->refresh()->only(['status', 'failure_reason', 'created_count']))->toBe(['status' => ImportRunStatus::Finished, 'failure_reason' => null, 'created_count' => 3])
        ->and(Constituent::query()->count())->toBe(3);
});

it('leaves nothing behind for a row that is refused part of the way through', function () {
    $run = checkImport(ImportType::Constituents, "First Name,Last Name,Email\nAda,Lovelace,ada@example.org\nGrace,Hopper,grace@example.org\n");

    // The second row passed the check, and is refused once its constituent has been created.
    $row = $run->rows()->where('row_number', 3)->sole();
    $row->forceFill(['parsed' => [...$row->parsed ?? [], 'email' => 'not an address']])->save();

    $run = runImport($run);

    expect(importRows($run))->toBe([2 => ['created', 'Imported as Ada Lovelace.'], 3 => ['failed', 'Enter a valid email address.']])
        ->and($run->only(['status', 'created_count', 'failed_count']))->toBe(['status' => ImportRunStatus::Finished, 'created_count' => 1, 'failed_count' => 1])
        ->and(Constituent::query()->pluck('display_name')->all())->toBe(['Ada Lovelace'])
        ->and(Household::query()->count())->toBe(1);
});

it('reports a failure it did not expect, and tells the row only that it was not saved', function () {
    Exceptions::fake();
    $run = checkImport(ImportType::Constituents, THREE_PEOPLE_CSV);

    $row = $run->rows()->where('row_number', 3)->sole();
    $row->forceFill(['parsed' => [...$row->parsed ?? [], 'first_name' => ['not', 'a', 'name']]])->save();

    $run = runImport($run);

    expect(importRows($run)[3])->toBe(['failed', 'Something unexpected kept this row from being imported. Nothing was saved for it.'])
        ->and($run->only(['status', 'created_count', 'failed_count']))->toBe(['status' => ImportRunStatus::Finished, 'created_count' => 2, 'failed_count' => 1])
        ->and(Constituent::query()->orderBy('id')->pluck('display_name')->all())->toBe(['Ada Lovelace', 'Alan Turing']);
    Exceptions::assertReportedCount(1);
});

describe('what the import pages show', function () {
    it('gives a few different values from each column', function () {
        $run = app(StartImportAction::class)->handle(
            ImportType::Constituents,
            'people.csv',
            "First Name,State,Notes\nAda,OR,\nGrace,OR,\nAlan,WA,\nKatherine,OR,\nMargaret,CA,\nHedy,NV,\nMary,TX,\n",
        );

        expect(app(ImportRunService::class)->samples($run))->toBe([
            0 => ['Ada', 'Grace', 'Alan', 'Katherine', 'Margaret'],
            1 => ['OR', 'WA', 'CA', 'NV', 'TX'],
            2 => [],
        ])
            ->and(app(ImportRunService::class)->samples($run, limit: 3)[0])->toBe(['Ada', 'Grace', 'Alan']);
    });

    it('writes the rows that were not imported as they were uploaded, each with its reason', function () {
        $run = runImport(checkImport(ImportType::Constituents, <<<'CSV'
            First Name,Last Name,Email,Shoe Size
            Ada,Lovelace,ada@example.org,7
            ,,nobody@example.org,8
            Ada,Lovelace,ada@example.org,9
            Grace,Hopper,grace at example,10
            CSV));
        $service = app(ImportRunService::class);

        expect($service->errorHeadings($run))->toBe(['First Name', 'Last Name', 'Email', 'Shoe Size', 'import_error'])
            // The duplicate on row 4 was skipped as it was asked to be, and is not a row to fix.
            ->and(iterator_to_array($service->errorRows($run), false))->toBe([
                ['', '', 'nobody@example.org', '8', 'This row has no name.'],
                ['Grace', 'Hopper', 'grace at example', '10', '"grace at example" is not an email address.'],
            ])
            ->and($service->errorFilename($run))->toBe('import-rows-to-fix.csv');
    });

    it('writes over the reason in a file that comes back with one', function () {
        $run = checkImport(ImportType::Constituents, "First Name,Last Name,Email,import_error\nGrace,Hopper,still not one,\"\"\"grace at example\"\" is not an email address.\"\n");
        $service = app(ImportRunService::class);

        expect($service->errorHeadings($run))->toBe(['First Name', 'Last Name', 'Email', 'import_error'])
            ->and(iterator_to_array($service->errorRows($run), false))->toBe([
                ['Grace', 'Hopper', 'still not one', '"still not one" is not an email address.'],
            ]);
    });

    it('says how far the check and the import have got', function () {
        $run = checkImport(ImportType::Constituents, "First Name,Last Name,Email\nAda,Lovelace,ada@example.org\n,,nobody@example.org\nGrace,Hopper,\nAlan,Turing,\n");
        $service = app(ImportRunService::class);

        expect($service->progress($run))->toBe(['done' => 4, 'total' => 4, 'percent' => 100]);

        $run->forceFill(['status' => ImportRunStatus::Importing, 'started_at' => now(), 'processed_count' => 1])->save();

        expect($service->progress($run))->toBe(['done' => 1, 'total' => 3, 'percent' => 33]);
    });

    it('says what each row is about', function () {
        $people = checkImport(ImportType::Constituents, "First Name,Last Name,Organization\nAda,Lovelace,\n,,Difference Engines Ltd\n");
        $gifts = checkImport(ImportType::Gifts, "Donor ID,Amount,Date\nC-1,\"1,250\",3/15/2024\nC-1,lots,3/15/2024\n");
        $service = app(ImportRunService::class);

        expect($people->rows()->orderBy('row_number')->get()->map(fn (ImportRunRow $row): string => $service->summary($people, $row))->all())
            ->toBe(['Ada Lovelace', 'Difference Engines Ltd'])
            ->and($gifts->rows()->orderBy('row_number')->get()->map(fn (ImportRunRow $row): string => $service->summary($gifts, $row))->all())
            ->toBe(['$1,250.00 on 3/15/2024', 'C-1, lots, 3/15/2024']);
    });
});
