<?php

declare(strict_types=1);

use App\Actions\Imports\CheckImportRunAction;
use App\Actions\Imports\ConfirmImportAction;
use App\Actions\Imports\Data\ImportOptionsData;
use App\Actions\Imports\Migrations\StartImportMigrationAction;
use App\Actions\Imports\ProcessImportRunAction;
use App\Actions\Imports\SaveImportMappingAction;
use App\Actions\Imports\StageImportRunAction;
use App\Actions\Imports\StartImportAction;
use App\Enums\DuplicatePolicy;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Jobs\ProcessImportRun;
use App\Models\Affiliation;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Models\ImportRunRowKey;
use App\Models\OrganizationSetting;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\FakeImportSource;

/*
 * A run of any length. A slice of its check or of its import does the same
 * work wherever in the run it is: it reads its own rows and no others, and
 * finds an earlier row through an index. What the page shows meanwhile is a
 * counter, and the rows are counted once, at the end.
 */

/**
 * A file of people, each with an ID, a name, and an email address of their
 * own, staged and waiting to be checked. Nothing is queued.
 */
function peopleToCheck(int $people): ImportRun
{
    Queue::fake();

    $rows = array_map(fn (int $number): string => "C-{$number},Person{$number},Lovelace,person{$number}@example.org", range(1, $people));
    $run = app(StartImportAction::class)->handle(ImportType::Constituents, 'people.csv', "Donor ID,First Name,Last Name,Email\n".implode("\n", $rows)."\n");

    return app(SaveImportMappingAction::class)->handle($run, $run->mapping, new ImportOptionsData);
}

/**
 * The work of each of the first three slices: the queries it ran, and the
 * rows of the run it read.
 *
 * @param  Closure(): mixed  $slice
 * @return array<int, array{queries: int, rows: int}>
 */
function workOfThreeSlices(Closure $slice): array
{
    $rowsRead = 0;
    Event::listen('eloquent.retrieved: '.ImportRunRow::class, function () use (&$rowsRead): void {
        $rowsRead++;
    });

    $work = [];

    foreach ([1, 2, 3] as $number) {
        $rowsRead = 0;
        DB::flushQueryLog();
        DB::enableQueryLog();

        $slice();

        $work[$number] = ['queries' => count(DB::getQueryLog()), 'rows' => $rowsRead];
        DB::disableQueryLog();
    }

    return $work;
}

beforeEach(fn () => organizationReadyForReceipts());

it('checks a slice of a long file by reading its own rows and no others', function () {
    $run = peopleToCheck(12);

    $work = workOfThreeSlices(fn () => app(CheckImportRunAction::class)->handle($run, 3));

    // Each of a slice's three rows is read with the slice, and again under its lock.
    expect(array_column($work, 'rows'))->toBe([6, 6, 6])
        ->and($work[3]['queries'])->toBe($work[2]['queries'])
        ->and($run->refresh()->only(['status', 'row_cursor', 'processed_count', 'new_count']))->toBe([
            'status' => ImportRunStatus::Checking,
            'row_cursor' => 10,
            'processed_count' => 9,
            'new_count' => 9,
        ]);
});

it('imports a slice of a long run by reading its own rows and no others', function () {
    $run = app(CheckImportRunAction::class)->handle(peopleToCheck(12));
    $run = app(ConfirmImportAction::class)->handle($run, DuplicatePolicy::Skip);

    $work = workOfThreeSlices(fn () => app(ProcessImportRunAction::class)->handle($run, 3));

    expect(array_column($work, 'rows'))->toBe([6, 6, 6])
        ->and($work[3]['queries'])->toBe($work[2]['queries'])
        ->and($run->refresh()->only(['status', 'row_cursor', 'processed_count', 'created_count']))->toBe([
            'status' => ImportRunStatus::Importing,
            'row_cursor' => 10,
            'processed_count' => 9,
            'created_count' => 9,
        ])
        ->and(Constituent::query()->count())->toBe(9);
});

it('finds each person\'s organization without reading the rest of the run', function () {
    Queue::fake();
    $rows = array_map(fn (int $number): string => "C-{$number}o,,,Works {$number},\nC-{$number}p,Ada{$number},Vale,,C-{$number}o", range(1, 12));
    $run = app(StartImportAction::class)->handle(ImportType::Constituents, 'staff.csv', "Donor ID,First Name,Last Name,Organization,Employer ID\n".implode("\n", $rows)."\n");
    $run = app(SaveImportMappingAction::class)->handle($run, $run->mapping, new ImportOptionsData);

    $check = workOfThreeSlices(fn () => app(CheckImportRunAction::class)->handle($run, 6));

    expect($check[3]['queries'])->toBe($check[2]['queries']);

    $run = app(ConfirmImportAction::class)->handle(app(CheckImportRunAction::class)->handle($run), DuplicatePolicy::Skip);
    $work = workOfThreeSlices(fn () => app(ProcessImportRunAction::class)->handle($run, 6));

    expect($work[3]['queries'])->toBe($work[2]['queries'])
        ->and(Affiliation::query()->count())->toBe(9);
});

it('tells apart the people a file numbers apart without reading the rest of the run', function () {
    Queue::fake();
    $rows = array_map(fn (int $number): string => "C-{$number},Olga,Fairbanks,{$number} Fir Lane,97477", range(1, 12));
    $run = app(StartImportAction::class)->handle(ImportType::Constituents, 'namesakes.csv', "Donor ID,First Name,Last Name,Address,Zip\n".implode("\n", $rows)."\n");
    $run = app(SaveImportMappingAction::class)->handle($run, $run->mapping, new ImportOptionsData);

    $check = workOfThreeSlices(fn () => app(CheckImportRunAction::class)->handle($run, 3));

    // Each row after the first reads the one row it looks like, and none of the rows between.
    expect(array_column($check, 'rows'))->toBe([8, 9, 9])
        ->and($check[3]['queries'])->toBe($check[2]['queries']);

    $run = app(ConfirmImportAction::class)->handle(app(CheckImportRunAction::class)->handle($run), DuplicatePolicy::Skip);
    $work = workOfThreeSlices(fn () => app(ProcessImportRunAction::class)->handle($run, 3));

    expect($run->refresh()->only(['new_count', 'match_count']))->toBe(['new_count' => 12, 'match_count' => 0])
        ->and(array_column($work, 'rows'))->toBe([6, 6, 6])
        ->and($work[3]['queries'])->toBe($work[2]['queries'])
        ->and(Constituent::query()->count())->toBe(9);
});

it('settles who is the primary member of each household without reading the rest of the run', function () {
    Queue::fake();
    $rows = array_map(fn (int $number): string => "C-{$number}a,Ben{$number},Vale,H-{$number},Spouse\nC-{$number}b,Ada{$number},Vale,H-{$number},Primary", range(1, 12));
    $run = app(StartImportAction::class)->handle(ImportType::Constituents, 'couples.csv', "Donor ID,First Name,Last Name,Household ID,Household Role\n".implode("\n", $rows)."\n");
    $run = app(CheckImportRunAction::class)->handle(app(SaveImportMappingAction::class)->handle($run, $run->mapping, new ImportOptionsData));
    $run = app(ConfirmImportAction::class)->handle($run, DuplicatePolicy::Skip);

    $work = workOfThreeSlices(fn () => app(ProcessImportRunAction::class)->handle($run, 6));

    // Six rows, each read again under its lock, and one more for the person already in each of three households.
    expect(array_column($work, 'rows'))->toBe([15, 15, 15])
        ->and($work[3]['queries'])->toBe($work[2]['queries'])
        ->and(Constituent::query()->where('household_role', 'spouse')->count())->toBe(9)
        ->and(Constituent::query()->where('household_role', 'primary')->where('first_name', 'like', 'Ada%')->count())->toBe(9);
});

it('starts the import from the first row, wherever the check ended', function () {
    $run = app(CheckImportRunAction::class)->handle(peopleToCheck(3));

    expect($run->only(['status', 'row_cursor']))->toBe(['status' => ImportRunStatus::Ready, 'row_cursor' => 4]);

    $run = app(ConfirmImportAction::class)->handle($run, DuplicatePolicy::Skip);

    expect($run->row_cursor)->toBe(0);

    $run = app(ProcessImportRunAction::class)->handle($run);

    expect($run->only(['status', 'row_cursor', 'created_count']))->toBe(['status' => ImportRunStatus::Finished, 'row_cursor' => 4, 'created_count' => 3]);
});

it('passes rows that were left out without stopping at them', function () {
    Queue::fake();
    $run = app(StartImportAction::class)->handle(ImportType::Constituents, 'people.csv', "First Name,Last Name,Email\nAda,Lovelace,ada@example.org\n,,nobody@example.org\n,,no one\nGrace,Hopper,grace@example.org\n");
    $run = app(CheckImportRunAction::class)->handle(app(SaveImportMappingAction::class)->handle($run, $run->mapping, new ImportOptionsData));
    $run = app(ConfirmImportAction::class)->handle($run, DuplicatePolicy::Skip);

    // A slice that holds only rows with a problem moves the run on, and imports nothing.
    $run = app(ProcessImportRunAction::class)->handle($run, 1);
    $run = app(ProcessImportRunAction::class)->handle($run, 2);

    expect($run->only(['status', 'row_cursor', 'created_count', 'processed_count']))->toBe([
        'status' => ImportRunStatus::Importing,
        'row_cursor' => 4,
        'created_count' => 1,
        'processed_count' => 1,
    ]);

    $run = app(ProcessImportRunAction::class)->handle($run, 2);

    expect($run->only(['status', 'created_count', 'processed_count', 'issue_count']))->toBe([
        'status' => ImportRunStatus::Finished,
        'created_count' => 2,
        'processed_count' => 2,
        'issue_count' => 2,
    ]);
});

it('keeps what each row is known by only while the file is checked', function () {
    $run = peopleToCheck(3);

    $run = app(CheckImportRunAction::class)->handle($run, 2);

    expect(ImportRunRowKey::query()->where('import_run_id', $run->id)->distinct()->orderBy('row_number')->pluck('row_number')->all())->toBe([2, 3]);

    $run = app(CheckImportRunAction::class)->handle($run, 2);

    expect($run->status)->toBe(ImportRunStatus::Ready)
        ->and(ImportRunRowKey::query()->count())->toBe(0);
});

it('keeps the ID a row gives beside the row, for the rows that name it', function () {
    Queue::fake();
    $long = str_repeat('9', 200);
    $run = app(StartImportAction::class)->handle(ImportType::Constituents, 'people.csv', "Donor ID,First Name,Last Name\nC-1,Ada,Lovelace\n,Grace,Hopper\n{$long},Alan,Turing\n");
    $run = app(CheckImportRunAction::class)->handle(app(SaveImportMappingAction::class)->handle($run, $run->mapping, new ImportOptionsData));

    expect($run->rows()->orderBy('row_number')->pluck('source_id', 'row_number')->all())->toBe([
        2 => 'C-1',
        3 => null,
        // An ID too long for the column is kept as its hash, and looked for the same way.
        4 => 'sha256:'.hash('sha256', $long),
    ])->and(ImportRunRow::sourceId($long))->toBe('sha256:'.hash('sha256', $long))
        ->and(ImportRunRow::sourceId('C-1'))->toBe('C-1');
});

it('leaves a row as another worker found it', function () {
    Queue::fake();
    $run = app(StartImportAction::class)->handle(ImportType::Constituents, 'people.csv', "First Name,Last Name,Email\nAda,Lovelace,ada@example.org\nGrace,Hopper,grace@example.org\nAda,Lovelace,ada@example.org\n");
    $run = app(SaveImportMappingAction::class)->handle($run, $run->mapping, new ImportOptionsData);

    // A worker has read its slice. Before it checks a row, another worker checks the whole file, and the keys are dropped.
    $isRead = false;
    Event::listen('eloquent.retrieved: '.ImportRunRow::class, function () use ($run, &$isRead): void {
        if (! $isRead) {
            $isRead = true;
            app(CheckImportRunAction::class)->handle($run);
        }
    });

    $run = app(CheckImportRunAction::class)->handle($run);

    expect($run->only(['status', 'new_count', 'match_count', 'processed_count']))->toBe([
        'status' => ImportRunStatus::Ready,
        'new_count' => 2,
        'match_count' => 1,
        'processed_count' => 3,
    ])
        ->and(importRows($run))->toBe([2 => ['new', null], 3 => ['new', null], 4 => ['match', 'The same as row 2 of this file.']])
        ->and(ImportRunRowKey::query()->count())->toBe(0);
});

it('imports each row once when two workers take up the same rows', function () {
    $run = app(CheckImportRunAction::class)->handle(peopleToCheck(5));
    $run = app(ConfirmImportAction::class)->handle($run, DuplicatePolicy::Skip);

    // A worker has read its slice. Before it imports a row, another worker imports the first three.
    $isRead = false;
    Event::listen('eloquent.retrieved: '.ImportRunRow::class, function () use ($run, &$isRead): void {
        if (! $isRead) {
            $isRead = true;
            app(ProcessImportRunAction::class)->handle($run, 3);
        }
    });

    $run = app(ProcessImportRunAction::class)->handle($run);

    expect($run->only(['status', 'row_cursor', 'created_count', 'processed_count']))->toBe([
        'status' => ImportRunStatus::Finished,
        'row_cursor' => 6,
        'created_count' => 5,
        'processed_count' => 5,
    ])
        ->and(Constituent::query()->count())->toBe(5)
        ->and(Constituent::query()->pluck('first_name')->sort()->values()->all())->toBe(['Person1', 'Person2', 'Person3', 'Person4', 'Person5']);
});

it('never moves a run back to rows another worker has passed', function () {
    $run = app(CheckImportRunAction::class)->handle(peopleToCheck(5));
    $run = app(ConfirmImportAction::class)->handle($run, DuplicatePolicy::Skip);

    // A worker has read the first two rows. Before it imports one, another worker imports four.
    $isRead = false;
    Event::listen('eloquent.retrieved: '.ImportRunRow::class, function () use ($run, &$isRead): void {
        if (! $isRead) {
            $isRead = true;
            app(ProcessImportRunAction::class)->handle($run, 4);
        }
    });

    $run = app(ProcessImportRunAction::class)->handle($run, 2);

    expect($run->only(['status', 'row_cursor', 'created_count', 'processed_count']))->toBe([
        'status' => ImportRunStatus::Importing,
        'row_cursor' => 5,
        'created_count' => 4,
        'processed_count' => 4,
    ]);
});

it('counts a stopped import from its rows, and carries on from where it stood', function () {
    $run = app(CheckImportRunAction::class)->handle(peopleToCheck(5));
    $run = app(ConfirmImportAction::class)->handle($run, DuplicatePolicy::Skip);
    $run = app(ProcessImportRunAction::class)->handle($run, 2);

    // The worker imported one more row, and was lost before it saved how far it had got.
    $person = Constituent::factory()->create(['first_name' => 'Person3', 'last_name' => 'Lovelace']);
    $run->rows()->where('row_number', 4)->update(['status' => 'created', 'constituent_id' => $person->id, 'message' => 'Imported as Person3 Lovelace.']);
    (new ProcessImportRun($run))->failed(null);

    expect($run->refresh()->only(['status', 'row_cursor', 'created_count', 'processed_count']))->toBe([
        'status' => ImportRunStatus::Failed,
        'row_cursor' => 3,
        'created_count' => 3,
        'processed_count' => 3,
    ]);

    $run = app(ConfirmImportAction::class)->resume($run);

    // The counters go back to the rows the run has passed, so that the next slice counts the third row once.
    expect($run->only(['status', 'row_cursor', 'created_count', 'processed_count']))->toBe([
        'status' => ImportRunStatus::Importing,
        'row_cursor' => 3,
        'created_count' => 2,
        'processed_count' => 2,
    ]);

    $run = app(ProcessImportRunAction::class)->handle($run, 2);

    expect($run->only(['status', 'row_cursor', 'created_count', 'processed_count']))->toBe([
        'status' => ImportRunStatus::Importing,
        'row_cursor' => 5,
        'created_count' => 4,
        'processed_count' => 4,
    ]);

    $run = app(ProcessImportRunAction::class)->handle($run);

    expect($run->only(['status', 'created_count', 'processed_count']))->toBe(['status' => ImportRunStatus::Finished, 'created_count' => 5, 'processed_count' => 5])
        ->and(Constituent::query()->count())->toBe(5);
});

/**
 * A file of gifts from one donor, each split across two rows and each
 * followed by a part refund of it, staged and waiting to be checked.
 */
function splitGiftsToCheck(int $gifts): ImportRun
{
    Queue::fake();
    OrganizationSetting::query()->sole()->forceFill(['default_fund_id' => Fund::factory()->create()->id])->save();
    app(OrganizationSettingsService::class)->forget();
    importedDonor('C-1');

    $rows = array_map(fn (int $number): string => "C-1,G-{$number},60.00,3/15/2024,\nC-1,G-{$number},40.00,3/15/2024,\n,R-{$number},-25.00,4/1/2024,G-{$number}", range(1, $gifts));
    $run = app(StartImportAction::class)->handle(ImportType::Gifts, 'gifts.csv', "Donor ID,Gift ID,Amount,Date,Refund Of\n".implode("\n", $rows)."\n");

    return app(SaveImportMappingAction::class)->handle($run, $run->mapping, ImportOptionsData::fromArray($run->options));
}

it('checks and imports split gifts and refunds by reading the rows of each gift and no others', function () {
    $run = splitGiftsToCheck(12);

    $checked = workOfThreeSlices(fn () => app(CheckImportRunAction::class)->handle($run, 6));

    expect($checked[3])->toBe($checked[2])
        ->and($run->refresh()->only(['row_cursor', 'new_count', 'issue_count']))->toBe(['row_cursor' => 19, 'new_count' => 18, 'issue_count' => 0]);

    $run = app(ConfirmImportAction::class)->handle(app(CheckImportRunAction::class)->handle($run), DuplicatePolicy::Skip);

    $imported = workOfThreeSlices(fn () => app(ProcessImportRunAction::class)->handle($run, 6));

    expect($imported[3])->toBe($imported[2])
        ->and($run->refresh()->only(['row_cursor', 'created_count', 'failed_count']))->toBe(['row_cursor' => 19, 'created_count' => 18, 'failed_count' => 0])
        ->and(Gift::query()->where('entry_type', 'gift')->pluck('amount_cents')->unique()->all())->toBe([10_000])
        ->and((int) Gift::query()->sum('amount_cents'))->toBe(6 * 7_500);
});

it('takes each gift on file for one of the rows a file numbers apart, with no more queries as the run goes on', function () {
    Queue::fake();
    OrganizationSetting::query()->sole()->forceFill(['default_fund_id' => Fund::factory()->create()->id])->save();
    app(OrganizationSettingsService::class)->forget();
    $donor = importedDonor('C-1');

    foreach (range(1, 6) as $ignored) {
        recordGift($donor, 10_000, giftDate: '2024-03-15');
    }

    $rows = array_map(fn (int $number): string => "C-1,G-{$number},100.00,3/15/2024", range(1, 12));
    $run = app(StartImportAction::class)->handle(ImportType::Gifts, 'gifts.csv', "Donor ID,Gift ID,Amount,Date\n".implode("\n", $rows)."\n");
    $run = app(SaveImportMappingAction::class)->handle($run, $run->mapping, ImportOptionsData::fromArray($run->options));

    $checked = workOfThreeSlices(fn () => app(CheckImportRunAction::class)->handle($run, 3));

    expect($checked[3])->toBe($checked[2]);

    $run = app(ConfirmImportAction::class)->handle(app(CheckImportRunAction::class)->handle($run), DuplicatePolicy::Skip);

    expect($run->only(['match_count', 'new_count']))->toBe(['match_count' => 6, 'new_count' => 6]);

    $imported = workOfThreeSlices(fn () => app(ProcessImportRunAction::class)->handle($run, 3));
    $run = app(ProcessImportRunAction::class)->handle($run);

    expect($imported[2]['rows'])->toBe($imported[1]['rows'])
        ->and($run->only(['skipped_count', 'created_count']))->toBe(['skipped_count' => 6, 'created_count' => 6])
        ->and(Gift::query()->count())->toBe(12);
});

it('records a gift once when two workers take up its rows', function () {
    $run = app(CheckImportRunAction::class)->handle(splitGiftsToCheck(2));
    $run = app(ConfirmImportAction::class)->handle($run, DuplicatePolicy::Skip);

    // A worker has read its slice. Before it imports a row, another worker imports the first row, and with it the gift's second.
    $isRead = false;
    Event::listen('eloquent.retrieved: '.ImportRunRow::class, function () use ($run, &$isRead): void {
        if (! $isRead) {
            $isRead = true;
            app(ProcessImportRunAction::class)->handle($run, 1);
        }
    });

    $run = app(ProcessImportRunAction::class)->handle($run);

    expect($run->only(['status', 'created_count', 'processed_count']))->toBe(['status' => ImportRunStatus::Finished, 'created_count' => 6, 'processed_count' => 6])
        ->and(Gift::query()->orderBy('id')->pluck('amount_cents')->all())->toBe([10_000, -2_500, 10_000, -2_500]);
});

it('finds the donor of each gift of a migration among the rows before it by an index', function () {
    Queue::fake();
    OrganizationSetting::query()->sole()->forceFill(['default_fund_id' => Fund::factory()->create()->id])->save();
    app(OrganizationSettingsService::class)->forget();
    $people = array_map(fn (int $number): array => ['legacy_id' => "C-{$number}", 'first_name' => "Person{$number}", 'last_name' => 'Lovelace'], range(1, 12));
    $gifts = array_map(fn (int $number): array => ['legacy_gift_id' => "G-{$number}", 'constituent_legacy_id' => "C-{$number}", 'amount' => '10.00', 'gift_date' => '2024-03-15'], range(1, 12));
    FakeImportSource::install(['constituents' => $people, 'gifts' => $gifts], pageSize: 50);

    $migration = app(StartImportMigrationAction::class)->handle(FakeImportSource::KEY, [ImportType::Constituents, ImportType::Gifts]);
    [$donors, $run] = $migration->runs->all();

    app(StageImportRunAction::class)->handle($donors);
    app(CheckImportRunAction::class)->handle($donors);
    app(StageImportRunAction::class)->handle($run);

    $work = workOfThreeSlices(fn () => app(CheckImportRunAction::class)->handle($run, 3));

    // Each of a slice's three rows is read with the slice and under its lock, and with each the one row that holds its donor.
    expect(array_column($work, 'rows'))->toBe([9, 9, 9])
        ->and($work[3]['queries'])->toBe($work[2]['queries'])
        ->and($run->refresh()->only(['status', 'row_cursor', 'new_count', 'issue_count']))->toBe([
            'status' => ImportRunStatus::Checking,
            'row_cursor' => 9,
            'new_count' => 9,
            'issue_count' => 0,
        ]);
});
