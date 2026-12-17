<?php

declare(strict_types=1);

use App\Actions\Imports\CheckImportRunAction;
use App\Actions\Imports\ConfirmImportAction;
use App\Actions\Imports\DiscardImportAction;
use App\Actions\Imports\KeepLegacyIdAction;
use App\Actions\Imports\Migrations\AdvanceImportMigrationAction;
use App\Actions\Imports\Migrations\ConfirmImportMigrationAction;
use App\Actions\Imports\Migrations\DiscardImportMigrationAction;
use App\Actions\Imports\Migrations\StartImportMigrationAction;
use App\Actions\Imports\ProcessImportRunAction;
use App\Actions\Imports\StageImportRunAction;
use App\Enums\DuplicateConfidence;
use App\Enums\DuplicatePolicy;
use App\Enums\ImportMigrationStatus;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Exceptions\ImportSourceUnavailableException;
use App\Exceptions\InvariantViolationException;
use App\Jobs\CheckImportRun;
use App\Jobs\ProcessImportRun;
use App\Jobs\StageImportRun;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\ImportMigration;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Models\ImportRunRowKey;
use App\Models\User;
use App\Services\Constituents\DuplicateConstituentService;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\Extensions\RecordsWrites;
use Tests\Fixtures\FakeImportSource;

/*
 * A migration: the records of another system, brought over a kind at a
 * time. Its runs are read and checked in order as one dry run, a person
 * sees what they would do, and only then are they imported, in the same
 * order, through the actions every import uses.
 */

/**
 * What the other system holds. One of its funds is on file already, one
 * of its people has no name, and two of its gifts cannot come over: one
 * from the person with no name, and one from someone it has no record of.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function recordsToMigrate(): array
{
    return [
        ImportType::Funds->value => [
            ['legacy_id' => 'F-1', 'name' => 'Building Fund', 'code' => 'BLDG', 'restriction' => 'restricted'],
            ['legacy_id' => 'F-2', 'name' => 'General Operating Fund'],
        ],
        ImportType::Campaigns->value => [
            ['legacy_id' => 'A-1', 'name' => 'Annual Fund'],
            ['legacy_id' => 'A-2', 'name' => 'Spring Appeal', 'parent_legacy_id' => 'A-1'],
        ],
        ImportType::Constituents->value => [
            ['legacy_id' => 'N-1', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.org'],
            ['legacy_id' => 'N-2', 'first_name' => 'Grace', 'last_name' => 'Hopper'],
            ['legacy_id' => 'N-3', 'type' => 'organization', 'organization_name' => 'Analytical Engines Ltd'],
            ['legacy_id' => 'N-4', 'email' => 'nameless@example.org'],
        ],
        ImportType::Gifts->value => [
            ['legacy_gift_id' => 'G-1', 'constituent_legacy_id' => 'N-1', 'amount' => '1250.00', 'gift_date' => '2024-03-15', 'fund_legacy_id' => 'F-1', 'campaign_legacy_id' => 'A-2'],
            ['legacy_gift_id' => 'G-2', 'constituent_legacy_id' => 'N-3', 'amount' => '50', 'gift_date' => '2024-04-01', 'fund_legacy_id' => 'F-2'],
            ['legacy_gift_id' => 'G-3', 'constituent_legacy_id' => 'N-4', 'amount' => '75.50', 'gift_date' => '2024-04-02'],
            ['legacy_gift_id' => 'G-4', 'constituent_legacy_id' => 'N-404', 'amount' => '5', 'gift_date' => '2024-04-03'],
            ['legacy_gift_id' => 'G-5', 'constituent_legacy_id' => 'N-2', 'amount' => '10.10', 'gift_date' => '2024-12-31'],
        ],
    ];
}

/**
 * Start a migration of the funds, campaigns, constituents, and gifts the
 * source holds, or of the kinds given. With the queue at work, it is read
 * and checked to the end.
 *
 * @param  list<ImportType>|null  $types
 */
function startMigration(?array $types = null, bool $markAcknowledged = true): ImportMigration
{
    $types ??= [ImportType::Funds, ImportType::Campaigns, ImportType::Constituents, ImportType::Gifts];

    return app(StartImportMigrationAction::class)
        ->handle(FakeImportSource::KEY, $types, $markAcknowledged, User::factory()->create())
        ->refresh();
}

function importMigration(ImportMigration $migration): ImportMigration
{
    return app(ConfirmImportMigrationAction::class)->handle($migration)->refresh();
}

/**
 * The run of one kind in a migration.
 */
function runOf(ImportMigration $migration, ImportType $type): ImportRun
{
    return $migration->runs()->where('type', $type)->sole();
}

/**
 * Where each run of a migration stands, in order.
 *
 * @return list<string>
 */
function runsOf(ImportMigration $migration): array
{
    return $migration->runs()->get()->map(fn (ImportRun $run): string => "{$run->type->value}: {$run->status->value}")->all();
}

/**
 * Do the import's queued work by hand, a slice at a time, until the
 * migration has nothing under way.
 */
function workThrough(ImportMigration $migration): ImportMigration
{
    while (($run = $migration->refresh()->currentRun()) !== null && $run->status === ImportRunStatus::Importing) {
        (new ProcessImportRun($run))->handle(app(ProcessImportRunAction::class));
    }

    return $migration->refresh();
}

beforeEach(function () {
    $this->general = defaultFund('General Operating Fund');
});

it('reads and checks one kind at a time, in the order they are imported', function () {
    $source = FakeImportSource::install(recordsToMigrate());
    $admin = User::factory()->create();

    $migration = app(StartImportMigrationAction::class)
        ->handle(FakeImportSource::KEY, [ImportType::Gifts, ImportType::Funds, ImportType::Constituents, ImportType::Campaigns], startedBy: $admin)
        ->refresh();

    expect($migration->only(['source', 'status', 'options', 'created_by', 'started_at']))->toBe([
        'source' => 'northwind',
        'status' => ImportMigrationStatus::Ready,
        'options' => ['types' => ['funds', 'campaigns', 'constituents', 'gifts'], 'mark_acknowledged' => true],
        'created_by' => $admin->id,
        'started_at' => null,
    ])
        ->and($migration->runs->map(fn (ImportRun $run): array => $run->only(['position', 'type', 'status', 'source', 'reference_source', 'created_by', 'row_count', 'new_count', 'match_count', 'issue_count']))->all())->toBe([
            ['position' => 1, 'type' => ImportType::Funds, 'status' => ImportRunStatus::Ready, 'source' => 'northwind', 'reference_source' => 'legacy_import:northwind', 'created_by' => $admin->id, 'row_count' => 2, 'new_count' => 1, 'match_count' => 1, 'issue_count' => 0],
            ['position' => 2, 'type' => ImportType::Campaigns, 'status' => ImportRunStatus::Ready, 'source' => 'northwind', 'reference_source' => 'legacy_import:northwind', 'created_by' => $admin->id, 'row_count' => 2, 'new_count' => 2, 'match_count' => 0, 'issue_count' => 0],
            ['position' => 3, 'type' => ImportType::Constituents, 'status' => ImportRunStatus::Ready, 'source' => 'northwind', 'reference_source' => 'legacy_import:northwind', 'created_by' => $admin->id, 'row_count' => 4, 'new_count' => 3, 'match_count' => 0, 'issue_count' => 1],
            ['position' => 4, 'type' => ImportType::Gifts, 'status' => ImportRunStatus::Ready, 'source' => 'northwind', 'reference_source' => 'legacy_import:northwind', 'created_by' => $admin->id, 'row_count' => 5, 'new_count' => 3, 'match_count' => 0, 'issue_count' => 2],
        ])
        // Each kind was read to its last page before the next was begun.
        ->and(array_values(array_unique(array_map(fn (array $asked): string => $asked[0]->value, $source->asked))))->toBe(['funds', 'campaigns', 'constituents', 'gifts'])
        ->and(array_map(fn (array $asked): string => $asked[0]->value, $source->asked))->toBe([
            'funds', 'campaigns', 'constituents', 'constituents', 'gifts', 'gifts', 'gifts',
        ]);
});

it('finds a gift new when its donor, fund, and campaign are rows waiting to be imported', function () {
    FakeImportSource::install(recordsToMigrate());

    $migration = startMigration();
    $gifts = runOf($migration, ImportType::Gifts);

    expect(importRows($gifts))->toBe([
        1 => ['new', null],
        2 => ['new', null],
        3 => ['issue', 'The donor, "N-4", is on row 4 of the constituents, and that row has a problem. This gift can be imported once that row is.'],
        4 => ['issue', 'The donor, "N-404", is not among the constituents of this migration, and is not on file.'],
        5 => ['new', null],
    ])
        // No one the gifts name is on file yet, so no row is tied to a record.
        ->and($gifts->rows()->whereNotNull('constituent_id')->count())->toBe(0)
        ->and(importRows(runOf($migration, ImportType::Constituents))[4][0])->toBe('issue');
});

it('says when a fund or a campaign a gift names is not coming over', function (array $gift, string $issue) {
    $records = recordsToMigrate();
    $records['funds'][0]['restriction'] = 'sometimes';
    $records['gifts'] = [['legacy_gift_id' => 'G-1', 'constituent_legacy_id' => 'N-1', 'amount' => '10', 'gift_date' => '2024-03-15', ...$gift]];
    FakeImportSource::install($records);

    expect(importRows(runOf(startMigration(), ImportType::Gifts)))->toBe([1 => ['issue', $issue]]);
})->with([
    'a fund whose row has a problem' => [['fund_legacy_id' => 'F-1'], 'The fund, "F-1", is on row 1 of the funds, and that row has a problem. This gift can be imported once that row is.'],
    'a fund the source does not hold' => [['fund_legacy_id' => 'F-404'], 'The fund, "F-404", is not among the funds of this migration, and is not on file.'],
    'a campaign the source does not hold' => [['fund_legacy_id' => 'F-2', 'campaign_legacy_id' => 'A-404'], 'The campaign, "A-404", is not among the campaigns of this migration, and is not on file.'],
]);

it('looks for a record a gift names among the records on file when the migration brings none of that kind', function () {
    FakeImportSource::install(recordsToMigrate());

    $migration = startMigration([ImportType::Gifts]);

    expect(importRows(runOf($migration, ImportType::Gifts))[1])
        ->toBe(['issue', 'No constituent has the legacy ID "N-1". Import constituents first, or correct the ID.']);
});

it('writes to no record while a migration is read and checked', function () {
    FakeImportSource::install([
        ...recordsToMigrate(),
        ImportType::Notes->value => [['legacy_id' => 'T-1', 'constituent_legacy_id' => 'N-1', 'occurred_on' => '2024-02-01', 'body' => 'Called to say thank you.']],
    ]);
    $admin = User::factory()->create();

    $written = RecordsWrites::during(fn () => app(StartImportMigrationAction::class)->handle(FakeImportSource::KEY, ImportType::cases(), startedBy: $admin));
    $tables = array_values(array_unique($written));
    sort($tables);

    expect($tables)->toBe(['import_migrations', 'import_run_row_keys', 'import_run_rows', 'import_runs'])
        ->and([Fund::query()->count(), Campaign::query()->count(), Constituent::query()->count(), Gift::query()->count()])->toBe([1, 0, 0, 0]);
});

it('imports one kind at a time once a person starts it, and agrees with the source to the cent', function () {
    FakeImportSource::install(recordsToMigrate());

    $migration = importMigration(startMigration());

    expect($migration->status)->toBe(ImportMigrationStatus::Finished)
        ->and($migration->started_at)->not->toBeNull()
        ->and($migration->finished_at)->not->toBeNull()
        ->and($migration->runs->map(fn (ImportRun $run): array => $run->only(['type', 'status', 'duplicate_policy', 'created_count', 'skipped_count', 'failed_count']))->all())->toBe([
            ['type' => ImportType::Funds, 'status' => ImportRunStatus::Finished, 'duplicate_policy' => DuplicatePolicy::Skip, 'created_count' => 1, 'skipped_count' => 1, 'failed_count' => 0],
            ['type' => ImportType::Campaigns, 'status' => ImportRunStatus::Finished, 'duplicate_policy' => DuplicatePolicy::Skip, 'created_count' => 2, 'skipped_count' => 0, 'failed_count' => 0],
            ['type' => ImportType::Constituents, 'status' => ImportRunStatus::Finished, 'duplicate_policy' => DuplicatePolicy::CreateNew, 'created_count' => 3, 'skipped_count' => 0, 'failed_count' => 0],
            ['type' => ImportType::Gifts, 'status' => ImportRunStatus::Finished, 'duplicate_policy' => DuplicatePolicy::CreateNew, 'created_count' => 3, 'skipped_count' => 0, 'failed_count' => 0],
        ]);

    $legacyId = fn (Fund|Gift $record): ?string => $record->externalReferences()->where('source', 'legacy_import:northwind')->value('external_id');

    // 1,250.00 + 50.00 + 10.10: the three gifts whose donors came over.
    expect((int) Gift::query()->sum('amount_cents'))->toBe(131_010)
        ->and(Gift::query()->with('donor')->orderBy('id')->get()->map(function (Gift $gift) use ($legacyId): array {
            $designation = $gift->designations()->sole();

            return [$legacyId($gift), $gift->donor->display_name, $gift->amount_cents, $designation->fund->name, $designation->campaign?->name, $gift->acknowledged_elsewhere];
        })->all())->toBe([
            ['G-1', 'Ada Lovelace', 125_000, 'Building Fund', 'Spring Appeal', true],
            ['G-2', 'Analytical Engines Ltd', 5_000, 'General Operating Fund', null, true],
            ['G-5', 'Grace Hopper', 1_010, 'General Operating Fund', null, true],
        ])
        // The fund on file was used as it is, and is now known by the ID the other system gave it.
        ->and(Fund::query()->where('name', 'General Operating Fund')->count())->toBe(1)
        ->and($legacyId($this->general))->toBe('F-2')
        ->and(Campaign::query()->where('name', 'Spring Appeal')->sole()->parent?->name)->toBe('Annual Fund');
});

it('takes a gift that does not say as not yet acknowledged when the migration was told so', function () {
    FakeImportSource::install(recordsToMigrate());

    importMigration(startMigration(markAcknowledged: false));

    expect(Gift::query()->pluck('acknowledged_elsewhere')->unique()->all())->toBe([false]);
});

it('creates nothing when the same migration is run again', function () {
    FakeImportSource::install(recordsToMigrate());

    importMigration(startMigration());
    $onFile = [Fund::query()->count(), Campaign::query()->count(), Constituent::query()->count(), Gift::query()->count()];

    $again = startMigration();

    expect(importRows(runOf($again, ImportType::Constituents))[1])->toBe(['match', 'Already on file as Ada Lovelace, with the same legacy ID.'])
        ->and($again->runs->map(fn (ImportRun $run): array => [$run->new_count, $run->match_count, $run->issue_count])->all())->toBe([
            [0, 2, 0],
            [0, 2, 0],
            [0, 3, 1],
            [0, 3, 2],
        ]);

    $again = importMigration($again);

    expect($again->status)->toBe(ImportMigrationStatus::Finished)
        ->and((int) $again->runs->sum('created_count'))->toBe(0)
        ->and((int) $again->runs->sum('skipped_count'))->toBe(10)
        ->and([Fund::query()->count(), Campaign::query()->count(), Constituent::query()->count(), Gift::query()->count()])->toBe($onFile)
        ->and((int) Gift::query()->sum('amount_cents'))->toBe(131_010);
});

it('brings in a constituent who looks like one on file as a record of their own, and says so', function () {
    $onFile = personOnFile('Ada', 'Lovelace', email: 'ada@example.org');
    buildMatchKeys();
    FakeImportSource::install(recordsToMigrate());

    $migration = startMigration([ImportType::Constituents]);

    expect(importRows(runOf($migration, ImportType::Constituents))[1])->toBe([
        'new',
        'Looks like Ada Lovelace, who is on file with the same email and name. Comes in as a record of its own, for you to compare under likely duplicates.',
    ]);

    importMigration($migration);

    $people = Constituent::query()->where('last_name', 'Lovelace')->orderBy('id')->get();

    // Nothing was folded into the record on file: there are two, and the review of duplicates has the pair.
    expect($people)->toHaveCount(2)
        ->and($people[0]->is($onFile))->toBeTrue()
        ->and($onFile->externalReferences()->count())->toBe(0)
        ->and($people[1]->externalReferences()->value('external_id'))->toBe('N-1')
        ->and(app(DuplicateConstituentService::class)->count(DuplicateConfidence::Likely))->toBe(1);
});

it('records a gift that looks like one on file as a gift of its own, and says so', function () {
    $donor = personOnFile('Ada', 'Lovelace');
    app(KeepLegacyIdAction::class)->handle($donor, 'legacy_import:northwind', 'N-1');
    $onFile = recordGift($donor, 125_000, giftDate: '2024-03-15');
    FakeImportSource::install(['gifts' => [['legacy_gift_id' => 'G-1', 'constituent_legacy_id' => 'N-1', 'amount' => '1250.00', 'gift_date' => '2024-03-15']]]);

    $migration = startMigration([ImportType::Gifts]);

    expect(importRows(runOf($migration, ImportType::Gifts)))->toBe([
        1 => ['new', "Looks like gift {$onFile->id}: $1,250.00 from Ada Lovelace on 3/15/2024. Comes in as a gift of its own."],
    ]);

    importMigration($migration);

    expect($donor->gifts()->count())->toBe(2)
        ->and((int) $donor->gifts()->sum('amount_cents'))->toBe(250_000);
});

it('needs an ID of the other system for every constituent and gift', function () {
    FakeImportSource::install([
        'constituents' => [['legacy_id' => 'N-1', 'first_name' => 'Ada', 'last_name' => 'Lovelace'], ['first_name' => 'Grace', 'last_name' => 'Hopper']],
        'gifts' => [['legacy_gift_id' => '', 'constituent_legacy_id' => 'N-1', 'amount' => '10', 'gift_date' => '2024-03-15']],
    ]);

    $migration = startMigration([ImportType::Constituents, ImportType::Gifts]);

    expect(importRows(runOf($migration, ImportType::Constituents))[2])
        ->toBe(['issue', 'This record has no ID from the system it comes from. Without one it could not be told from a copy of itself if the migration were run again.'])
        ->and(importRows(runOf($migration, ImportType::Gifts))[1])
        ->toBe(['issue', 'This gift has no ID from the system it comes from. Without one it could not be told from a copy of itself if the migration were run again.']);
});

it('counts a constituent the other system lists twice once', function () {
    FakeImportSource::install(['constituents' => [
        ['legacy_id' => 'N-1', 'first_name' => 'Ada', 'last_name' => 'Lovelace'],
        ['legacy_id' => 'N-1', 'first_name' => 'Ada', 'last_name' => 'Lovelace'],
        // The same name under another ID is another person, as far as a migration can tell.
        ['legacy_id' => 'N-2', 'first_name' => 'Ada', 'last_name' => 'Lovelace'],
    ]]);

    $migration = startMigration([ImportType::Constituents]);

    expect(importRows(runOf($migration, ImportType::Constituents)))->toBe([
        1 => ['new', null],
        2 => ['match', 'The same as row 1 of these constituents.'],
        3 => ['new', null],
    ]);

    importMigration($migration);

    expect(Constituent::query()->count())->toBe(2);
});

it('passes through a kind with nothing to import', function () {
    $records = recordsToMigrate();
    $records['funds'] = [['legacy_id' => 'F-1', 'name' => 'Building Fund', 'restriction' => 'sometimes']];
    $records['gifts'] = [['legacy_gift_id' => 'G-5', 'constituent_legacy_id' => 'N-2', 'amount' => '10.10', 'gift_date' => '2024-12-31']];
    FakeImportSource::install($records);

    $migration = importMigration(startMigration());

    expect($migration->status)->toBe(ImportMigrationStatus::Finished)
        ->and(runOf($migration, ImportType::Funds)->only(['status', 'created_count', 'issue_count']))->toBe(['status' => ImportRunStatus::Finished, 'created_count' => 0, 'issue_count' => 1])
        ->and(Gift::query()->sole()->amount_cents)->toBe(1_010);
});

it('refuses to import a migration in which no row passed the check', function () {
    FakeImportSource::install(['constituents' => [['first_name' => 'Grace', 'last_name' => 'Hopper']]]);

    $migration = startMigration([ImportType::Constituents]);

    expect(fn () => importMigration($migration))->toThrow(InvariantViolationException::class, 'No row passed the check, so there is nothing to import.')
        ->and($migration->refresh()->status)->toBe(ImportMigrationStatus::Ready);
});

it('refuses to start a migration', function (Closure $start, string $reason) {
    FakeImportSource::install(['funds' => recordsToMigrate()['funds']]);

    expect($start)->toThrow(InvariantViolationException::class, $reason)
        ->and(ImportMigration::query()->count())->toBe(0)
        ->and(ImportRun::query()->count())->toBe(0);
})->with([
    'of no kind of record' => [fn () => startMigration([]), 'Choose at least one kind of record to bring over.'],
    'of a kind the source does not hold' => [fn () => startMigration([ImportType::Funds, ImportType::Gifts]), 'Northwind Records has no gifts to import.'],
    'from a source that is not installed' => [
        fn () => app(StartImportMigrationAction::class)->handle('elsewhere', [ImportType::Funds]),
        'DonorOS cannot read from that source here. Check that its extension is installed and enabled.',
    ],
]);

it('allows one migration from a source at a time', function () {
    FakeImportSource::install(recordsToMigrate());

    $first = startMigration([ImportType::Funds]);

    expect(fn () => startMigration([ImportType::Campaigns]))
        ->toThrow(InvariantViolationException::class, 'A migration from this source is already under way. Finish it or discard it before starting another.');

    app(DiscardImportMigrationAction::class)->handle($first);

    expect(startMigration([ImportType::Campaigns])->status)->toBe(ImportMigrationStatus::Ready);
});

it('leaves a run of a migration to its migration', function (Closure $act) {
    FakeImportSource::install(recordsToMigrate());

    $migration = startMigration([ImportType::Funds]);
    $run = runOf($migration, ImportType::Funds);

    expect(fn () => $act($run))
        ->toThrow(InvariantViolationException::class, 'This import is part of a migration. Start, carry on, or discard the migration, and this import follows.')
        ->and($run->refresh()->status)->toBe(ImportRunStatus::Ready)
        ->and($run->canBeDiscarded())->toBeFalse()
        ->and(Fund::query()->count())->toBe(1);
})->with([
    'started alone' => [fn (ImportRun $run) => app(ConfirmImportAction::class)->handle($run, DuplicatePolicy::Skip)],
    'carried on alone' => [fn (ImportRun $run) => app(ConfirmImportAction::class)->resume($run)],
    'discarded alone' => [fn (ImportRun $run) => app(DiscardImportAction::class)->handle($run)],
]);

it('waits where the source stopped answering, and carries on from there', function () {
    $source = FakeImportSource::install(recordsToMigrate());
    // The funds are read, and then the source will not answer for the campaigns.
    $source->whileAsked = function () use ($source): void {
        if (count($source->asked) === 2) {
            $source->whileAsked = null;
            $source->failNext(new ImportSourceUnavailableException('Northwind Records is not answering.'));
        }
    };

    $migration = startMigration();

    expect($migration->status)->toBe(ImportMigrationStatus::Checking)
        ->and($migration->hasStopped())->toBeTrue()
        ->and($migration->stoppedReason())->toBe('Northwind Records is not answering.')
        ->and($migration->currentRun()?->type)->toBe(ImportType::Campaigns)
        ->and(runsOf($migration))->toBe(['funds: ready', 'campaigns: staging', 'constituents: staging', 'gifts: staging']);

    $migration = app(AdvanceImportMigrationAction::class)->resume($migration)->refresh();

    expect($migration->status)->toBe(ImportMigrationStatus::Ready)
        ->and($migration->hasStopped())->toBeFalse()
        ->and($migration->runs->pluck('row_count')->all())->toBe([2, 2, 4, 5]);
});

it('waits where a check stopped, and carries on from there', function () {
    FakeImportSource::install(recordsToMigrate(), pageSize: 10);
    Queue::fake();

    $migration = startMigration([ImportType::Funds, ImportType::Campaigns]);
    $funds = runOf($migration, ImportType::Funds);

    Queue::assertPushed(StageImportRun::class, fn (StageImportRun $job): bool => $job->run->is($funds));
    Queue::assertPushed(StageImportRun::class, 1);

    app(StageImportRunAction::class)->handle($funds);
    (new CheckImportRun($funds))->failed(null);

    expect($migration->refresh()->hasStopped())->toBeTrue()
        ->and($migration->stoppedReason())->toBe('The check stopped before it finished. Nothing was imported. Carry on to pick up where it left off.')
        ->and(runsOf($migration))->toBe(['funds: checking', 'campaigns: staging']);

    app(AdvanceImportMigrationAction::class)->resume($migration);

    expect($migration->refresh()->hasStopped())->toBeFalse();
    Queue::assertPushed(CheckImportRun::class, 2);

    expect(fn () => app(AdvanceImportMigrationAction::class)->resume($migration))
        ->toThrow(InvariantViolationException::class, 'This migration has not stopped.');
});

it('stops with the kind whose import stopped, holds the kinds after it, and carries on', function () {
    FakeImportSource::install(recordsToMigrate());

    $migration = startMigration();
    Queue::fake([ProcessImportRun::class]);
    $migration = importMigration($migration);

    $funds = runOf($migration, ImportType::Funds);
    (new ProcessImportRun($funds))->handle(app(ProcessImportRunAction::class));
    $campaigns = runOf($migration, ImportType::Campaigns);

    // The job that was importing the campaigns is lost.
    (new ProcessImportRun($campaigns))->failed(null);

    expect($migration->refresh()->status)->toBe(ImportMigrationStatus::Failed)
        ->and($migration->stoppedReason())->toBe('The import stopped before it finished. The rows already imported are kept. Continue the import to bring in the rest.')
        ->and($migration->finished_at)->not->toBeNull()
        ->and(runsOf($migration))->toBe(['funds: finished', 'campaigns: failed', 'constituents: ready', 'gifts: ready'])
        ->and(Constituent::query()->count())->toBe(0)
        ->and(fn () => app(DiscardImportMigrationAction::class)->handle($migration))
        ->toThrow(InvariantViolationException::class, 'This migration has already started, so it cannot be discarded.');

    $migration = app(AdvanceImportMigrationAction::class)->resume($migration)->refresh();

    expect($migration->only(['status', 'failure_reason', 'finished_at']))->toBe(['status' => ImportMigrationStatus::Importing, 'failure_reason' => null, 'finished_at' => null]);

    $migration = workThrough($migration);

    expect($migration->status)->toBe(ImportMigrationStatus::Finished)
        ->and(runsOf($migration))->toBe(['funds: finished', 'campaigns: finished', 'constituents: finished', 'gifts: finished'])
        ->and((int) Gift::query()->sum('amount_cents'))->toBe(131_010)
        ->and(Campaign::query()->count())->toBe(2);
});

it('says so when a gift is left out because a record it names was refused at the import', function () {
    $records = recordsToMigrate();
    $records['gifts'][1]['fund_legacy_id'] = 'F-1';
    FakeImportSource::install($records);

    $migration = startMigration();

    // Each passed the check, and is refused when its turn comes to be imported.
    Constituent::creating(fn (Constituent $constituent) => $constituent->last_name !== 'Lovelace' ?: throw new InvariantViolationException('Not this person.'));
    Fund::creating(fn (Fund $fund) => $fund->name !== 'Building Fund' ?: throw new InvariantViolationException('Not this fund.'));

    $migration = importMigration($migration);

    expect($migration->status)->toBe(ImportMigrationStatus::Finished)
        ->and(importRows(runOf($migration, ImportType::Funds))[1])->toBe(['failed', 'Not this fund.'])
        ->and(importRows(runOf($migration, ImportType::Constituents))[1])->toBe(['failed', 'Not this person.'])
        ->and(array_slice(importRows(runOf($migration, ImportType::Gifts)), 0, 2))->toBe([
            ['failed', 'The donor, "N-1", was not imported, so this gift was not either.'],
            ['failed', 'The fund or campaign this gift names was not imported, so this gift was not either.'],
        ])
        ->and(Gift::query()->sole()->amount_cents)->toBe(1_010);
});

it('discards a migration nothing has been imported from', function (Closure $reach) {
    FakeImportSource::install(recordsToMigrate());

    $migration = $reach();
    $discarded = app(DiscardImportMigrationAction::class)->handle($migration)->refresh();

    expect($discarded->status)->toBe(ImportMigrationStatus::Canceled)
        ->and($discarded->finished_at)->not->toBeNull()
        ->and($discarded->runs->pluck('status')->unique()->all())->toBe([ImportRunStatus::Canceled])
        ->and(ImportRunRow::query()->count())->toBe(0)
        ->and(ImportRunRowKey::query()->count())->toBe(0)
        ->and([Fund::query()->count(), Constituent::query()->count(), Gift::query()->count()])->toBe([1, 0, 0])
        ->and(fn () => app(DiscardImportMigrationAction::class)->handle($discarded))
        ->toThrow(InvariantViolationException::class, 'This migration was already discarded.')
        ->and(fn () => importMigration($discarded))
        ->toThrow(InvariantViolationException::class, 'This migration is not waiting to be started.');
})->with([
    'once it has been checked' => [fn (): ImportMigration => startMigration()],
    'while its first kind is being checked' => [function (): ImportMigration {
        Queue::fake();
        $migration = startMigration();
        $funds = runOf($migration, ImportType::Funds);

        do {
            $funds = app(StageImportRunAction::class)->handle($funds);
        } while ($funds->status === ImportRunStatus::Staging);

        return $migration;
    }],
]);

it('reads nothing more for a migration that was discarded', function () {
    $source = FakeImportSource::install(recordsToMigrate());
    Queue::fake();

    $migration = startMigration();
    $funds = runOf($migration, ImportType::Funds);
    app(DiscardImportMigrationAction::class)->handle($migration);

    // The job that was queued before the migration was discarded finds nothing to do.
    (new StageImportRun($funds))->handle(app(StageImportRunAction::class));
    (new CheckImportRun($funds))->handle(app(CheckImportRunAction::class));
    app(AdvanceImportMigrationAction::class)->forRun($funds);

    expect($source->asked)->toBe([])
        ->and($migration->refresh()->status)->toBe(ImportMigrationStatus::Canceled)
        ->and(ImportRunRow::query()->count())->toBe(0);
});

it('begins nothing a second time when it is asked to move on again', function () {
    FakeImportSource::install(recordsToMigrate());
    Queue::fake();

    $migration = startMigration([ImportType::Constituents, ImportType::Gifts]);
    $advance = app(AdvanceImportMigrationAction::class);
    $constituents = runOf($migration, ImportType::Constituents);

    // The first of two pages is read, and the migration is asked again while the reading is under way.
    expect(app(StageImportRunAction::class)->handle($constituents)->only(['status', 'row_count']))->toBe(['status' => ImportRunStatus::Staging, 'row_count' => 2]);
    $advance->handle($migration);
    $advance->forRun($constituents);

    Queue::assertPushed(StageImportRun::class, 1);

    // Once the import has begun, the run under way is not started again.
    app(StageImportRunAction::class)->handle($constituents);
    (new CheckImportRun($constituents))->handle(app(CheckImportRunAction::class));
    $gifts = runOf($migration, ImportType::Gifts);
    (new StageImportRun($gifts))->handle(app(StageImportRunAction::class));
    (new CheckImportRun($gifts))->handle(app(CheckImportRunAction::class));

    importMigration($migration->refresh());
    $advance->handle($migration);
    $advance->forRun($constituents);

    Queue::assertPushed(ProcessImportRun::class, 1);
    expect(runsOf($migration))->toBe(['constituents: importing', 'gifts: ready']);
});
