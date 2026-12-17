<?php

declare(strict_types=1);

use App\Actions\Imports\CheckImportRunAction;
use App\Actions\Imports\DiscardImportAction;
use App\Actions\Imports\SaveImportMappingAction;
use App\Actions\Imports\StageImportRunAction;
use App\Actions\Imports\StartImportAction;
use App\Actions\Imports\StartSourceImportAction;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Exceptions\InvariantViolationException;
use App\Jobs\StageImportRun;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\ImportRun;
use App\Models\Interaction;
use App\Models\User;
use App\Services\Imports\ImportRunService;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\FakeImportSource;

/*
 * An import whose rows are read from a source. From the first staged row
 * on it is the import an uploaded file gets: the same check, the same
 * actions, the same records.
 */

/**
 * What Northwind Records holds: two funds, two campaigns, three people,
 * four gifts, one of them from someone it has no record of, and two notes.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function northwindRecords(): array
{
    return [
        ImportType::Funds->value => [
            ['legacy_id' => 'F-1', 'name' => 'Building Fund', 'code' => 'BLDG', 'restriction' => 'restricted'],
            ['legacy_id' => 'F-2', 'name' => 'Scholarships', 'active' => 'no'],
        ],
        ImportType::Campaigns->value => [
            ['legacy_id' => 'A-1', 'name' => 'Annual Fund', 'starts_on' => '2024-01-01', 'ends_on' => '2024-12-31', 'goal' => '250000.00'],
            ['legacy_id' => 'A-2', 'name' => 'Spring Appeal', 'parent_legacy_id' => 'A-1'],
        ],
        ImportType::Constituents->value => [
            ['legacy_id' => 'N-1', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.org', 'address_line1' => '12 Analytical Way', 'city' => 'Cambridge', 'region' => 'MA', 'postal_code' => '02139'],
            ['legacy_id' => 'N-2', 'first_name' => 'Grace', 'last_name' => 'Hopper', 'household_key' => 'H-9'],
            ['legacy_id' => 'N-3', 'type' => 'organization', 'organization_name' => 'Analytical Engines Ltd'],
        ],
        ImportType::Gifts->value => [
            ['legacy_gift_id' => 'G-1', 'constituent_legacy_id' => 'N-1', 'amount' => '1250.00', 'gift_date' => '2024-03-15', 'fund_legacy_id' => 'F-1', 'campaign_legacy_id' => 'A-2', 'payment_method' => 'check'],
            ['legacy_gift_id' => 'G-2', 'constituent_legacy_id' => 'N-3', 'amount' => '50', 'gift_date' => '2024-04-01'],
            ['legacy_gift_id' => 'G-3', 'constituent_legacy_id' => 'N-404', 'amount' => '75.50', 'gift_date' => '2024-04-02'],
            ['legacy_gift_id' => 'G-4', 'constituent_legacy_id' => 'N-2', 'amount' => '10.10', 'gift_date' => '2024-12-31', 'fund_legacy_id' => 'F-2'],
        ],
        ImportType::Notes->value => [
            ['legacy_id' => 'T-1', 'constituent_legacy_id' => 'N-1', 'occurred_on' => '2024-02-01', 'type' => 'call', 'subject' => 'Thanked for the pledge', 'body' => 'Will give again in the spring.'],
            ['legacy_id' => 'T-2', 'constituent_legacy_id' => 'N-3', 'occurred_on' => '2024-05-05', 'body' => 'Met their new director.'],
        ],
    ];
}

/**
 * Records as the CSV file a person would write of them: a column for each
 * field, headed with the field's key.
 *
 * @param  list<array<string, mixed>>  $records
 */
function recordsAsCsv(array $records): string
{
    $headers = array_values(array_unique(array_merge(...array_map(array_keys(...), $records))));
    $file = fopen('php://temp', 'w+');

    foreach ([$headers, ...array_map(fn (array $record): array => array_map(fn (string $header): string => (string) ($record[$header] ?? ''), $headers), $records)] as $line) {
        fputcsv($file, $line, escape: '');
    }

    rewind($file);

    return (string) stream_get_contents($file);
}

beforeEach(function () {
    $this->general = defaultFund('General Operating Fund');
    $this->admin = User::factory()->create();
    $this->start = app(StartSourceImportAction::class);
});

it('imports the same records however the rows arrive', function (Closure $import) {
    FakeImportSource::install(northwindRecords());

    $runs = array_map(fn (ImportType $type): ImportRun => runImport($import($type)), ImportType::cases());

    expect(array_map(fn (ImportRun $run): array => $run->only(['status', 'reference_source', 'created_count', 'issue_count', 'failed_count']), $runs))->toBe([
        ['status' => ImportRunStatus::Finished, 'reference_source' => 'legacy_import:northwind', 'created_count' => 2, 'issue_count' => 0, 'failed_count' => 0],
        ['status' => ImportRunStatus::Finished, 'reference_source' => 'legacy_import:northwind', 'created_count' => 2, 'issue_count' => 0, 'failed_count' => 0],
        ['status' => ImportRunStatus::Finished, 'reference_source' => 'legacy_import:northwind', 'created_count' => 3, 'issue_count' => 0, 'failed_count' => 0],
        ['status' => ImportRunStatus::Finished, 'reference_source' => 'legacy_import:northwind', 'created_count' => 3, 'issue_count' => 1, 'failed_count' => 0],
        ['status' => ImportRunStatus::Finished, 'reference_source' => 'legacy_import:northwind', 'created_count' => 2, 'issue_count' => 0, 'failed_count' => 0],
    ])
        ->and(importRows($runs[3])[$runs[3]->isFromSource() ? 3 : 4])
        ->toBe(['issue', 'No constituent has the legacy ID "N-404". Import constituents first, or correct the ID.']);

    $legacyId = fn (Fund|Campaign|Constituent|Gift|Interaction $record): ?string => $record->externalReferences()->where('source', 'legacy_import:northwind')->value('external_id');

    expect(Fund::query()->whereKeyNot($this->general->id)->orderBy('id')->get()->map(fn (Fund $fund): array => [$legacyId($fund), $fund->name, $fund->code, $fund->restriction->value, $fund->isArchived()])->all())->toBe([
        ['F-1', 'Building Fund', 'BLDG', 'restricted', false],
        ['F-2', 'Scholarships', null, 'unrestricted', true],
    ])
        ->and(Campaign::query()->with('parent')->orderBy('id')->get()->map(fn (Campaign $campaign): array => [$legacyId($campaign), $campaign->name, $campaign->parent?->name, $campaign->goal_cents, $campaign->starts_on?->toDateString()])->all())->toBe([
            ['A-1', 'Annual Fund', null, 25_000_000, '2024-01-01'],
            ['A-2', 'Spring Appeal', 'Annual Fund', null, null],
        ])
        ->and(Constituent::query()->with(['primaryEmail', 'household'])->orderBy('id')->get()->map(fn (Constituent $constituent): array => [$legacyId($constituent), $constituent->display_name, $constituent->primaryEmail?->email, $constituent->household?->addresses()->value('postal_code')])->all())->toBe([
            ['N-1', 'Ada Lovelace', 'ada@example.org', '02139'],
            ['N-2', 'Grace Hopper', null, null],
            ['N-3', 'Analytical Engines Ltd', null, null],
        ])
        ->and(Gift::query()->with('donor')->orderBy('id')->get()->map(function (Gift $gift) use ($legacyId): array {
            $designation = $gift->designations()->sole();

            return [$legacyId($gift), $gift->donor->display_name, $gift->amount_cents, $gift->gift_date->toDateString(), $gift->payment_method->value, $designation->fund->name, $designation->campaign?->name, $gift->acknowledged_elsewhere];
        })->all())->toBe([
            ['G-1', 'Ada Lovelace', 125_000, '2024-03-15', 'check', 'Building Fund', 'Spring Appeal', true],
            ['G-2', 'Analytical Engines Ltd', 5_000, '2024-04-01', 'other', 'General Operating Fund', null, true],
            ['G-4', 'Grace Hopper', 1_010, '2024-12-31', 'other', 'Scholarships', null, true],
        ])
        ->and(Interaction::query()->with('constituent')->orderBy('id')->get()->map(fn (Interaction $note): array => [$legacyId($note), $note->constituent?->display_name, $note->type->value, $note->occurred_at?->toDateString(), $note->subject, $note->body])->all())->toBe([
            ['T-1', 'Ada Lovelace', 'call', '2024-02-01', 'Thanked for the pledge', 'Will give again in the spring.'],
            ['T-2', 'Analytical Engines Ltd', 'note', '2024-05-05', null, 'Met their new director.'],
        ]);
})->with([
    'read from a source' => [fn (ImportType $type): ImportRun => app(StartSourceImportAction::class)->handle(FakeImportSource::KEY, $type)->refresh()],
    'uploaded as files' => [fn (ImportType $type): ImportRun => checkImport($type, recordsAsCsv(northwindRecords()[$type->value]), referenceSource: 'legacy_import:northwind')],
]);

it('records the run with the source\'s fields as its columns, and reads it on the queue', function () {
    Queue::fake();
    FakeImportSource::install(northwindRecords());

    $run = $this->start->handle(FakeImportSource::KEY, ImportType::Constituents, $this->admin);

    // The columns are the fields the source's rows carry, in the order an import lists them.
    expect($run->only(['type', 'status', 'source', 'reference_source', 'original_filename', 'headers', 'mapping', 'created_by', 'row_count']))->toBe([
        'type' => ImportType::Constituents,
        'status' => ImportRunStatus::Staging,
        'source' => 'northwind',
        'reference_source' => 'legacy_import:northwind',
        'original_filename' => 'Northwind Records: Constituents and households',
        'headers' => ['legacy_id', 'type', 'first_name', 'last_name', 'organization_name', 'household_key', 'email', 'address_line1', 'city', 'region', 'postal_code'],
        'mapping' => ['legacy_id', 'type', 'first_name', 'last_name', 'organization_name', 'household_key', 'email', 'address_line1', 'city', 'region', 'postal_code'],
        'created_by' => $this->admin->id,
        'row_count' => 0,
    ])
        ->and($run->isFromSource())->toBeTrue();

    Queue::assertPushed(StageImportRun::class, fn (StageImportRun $job): bool => $job->run->is($run));
});

it('creates nothing when a source is read a second time', function () {
    FakeImportSource::install(northwindRecords());

    foreach ([1, 2] as $time) {
        $runs = array_map(fn (ImportType $type): ImportRun => runImport($this->start->handle(FakeImportSource::KEY, $type)->refresh()), ImportType::cases());
    }

    expect(array_map(fn (ImportRun $run): array => $run->only(['created_count', 'skipped_count']), $runs))->toBe([
        ['created_count' => 0, 'skipped_count' => 2],
        ['created_count' => 0, 'skipped_count' => 2],
        ['created_count' => 0, 'skipped_count' => 3],
        ['created_count' => 0, 'skipped_count' => 3],
        ['created_count' => 0, 'skipped_count' => 2],
    ])
        ->and([Fund::query()->count(), Campaign::query()->count(), Constituent::query()->count(), Gift::query()->count(), Interaction::query()->count()])->toBe([3, 2, 3, 3, 2]);
});

describe('starting', function () {
    it('refuses a source that is not registered', function () {
        expect(fn () => $this->start->handle('contoso', ImportType::Constituents))
            ->toThrow(InvariantViolationException::class, 'DonorOS cannot read from that source here. Check that its extension is installed and enabled.');
    });

    it('refuses a kind of record the source does not hold', function () {
        FakeImportSource::install([ImportType::Constituents->value => northwindRecords()['constituents']]);

        expect(fn () => $this->start->handle(FakeImportSource::KEY, ImportType::Gifts))
            ->toThrow(InvariantViolationException::class, 'Northwind Records has no gifts to import.');
    });

    it('refuses a source that is not connected, and names what to set', function () {
        FakeImportSource::install(northwindRecords())->connected = false;

        expect(fn () => $this->start->handle(FakeImportSource::KEY, ImportType::Constituents))
            ->toThrow(InvariantViolationException::class, 'Northwind Records is not connected. Set NORTHWIND_RECORDS_URL, NORTHWIND_RECORDS_KEY in the environment, and try again.');
    });

    it('refuses a field that an import does not read, and names it', function () {
        FakeImportSource::install([ImportType::Constituents->value => [['legacy_id' => 'N-1', 'last_name' => 'Lovelace', 'shoe_size' => '7']]]);

        expect(fn () => $this->start->handle(FakeImportSource::KEY, ImportType::Constituents))
            ->toThrow(InvariantViolationException::class, 'Northwind Records gives a field that an import of constituents does not read: shoe_size.');
    });

    it('refuses rows that lack what an import cannot do without', function () {
        FakeImportSource::install([ImportType::Constituents->value => [['legacy_id' => 'N-1', 'email' => 'ada@example.org']]]);

        expect(fn () => $this->start->handle(FakeImportSource::KEY, ImportType::Constituents))
            ->toThrow(InvariantViolationException::class, 'Match a column to a name');

        expect(ImportRun::query()->count())->toBe(0);
    });
});

describe('rows to fix', function () {
    beforeEach(function () {
        FakeImportSource::install([ImportType::Constituents->value => [
            ['legacy_id' => 'N-1', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.org'],
            ['legacy_id' => 'N-2', 'first_name' => 'Grace', 'last_name' => 'Hopper', 'email' => 'grace at example'],
        ]]);

        $this->run = runImport($this->start->handle(FakeImportSource::KEY, ImportType::Constituents)->refresh());
    });

    it('are written out under the fields\' keys, in a file named for the source', function () {
        $imports = app(ImportRunService::class);

        expect($imports->errorFilename($this->run))->toBe('northwind-constituents-rows-to-fix.csv')
            ->and($imports->errorHeadings($this->run))->toBe(['legacy_id', 'first_name', 'last_name', 'email', 'import_error'])
            ->and(iterator_to_array($imports->errorRows($this->run)))->toBe([['N-2', 'Grace', 'Hopper', 'grace at example', '"grace at example" is not an email address.']]);
    });

    it('come back as an uploaded file that needs no matching, under the source\'s name', function () {
        $corrected = "legacy_id,first_name,last_name,email,import_error\nN-1,Ada,Lovelace,ada@example.org,\nN-2,Grace,Hopper,grace@example.org,\"\"\"grace at example\"\" is not an email address.\"\n";

        $run = checkImport(ImportType::Constituents, $corrected, referenceSource: 'legacy_import:northwind');

        expect($run->mapping)->toBe([0 => 'legacy_id', 1 => 'first_name', 2 => 'last_name', 3 => 'email'])
            ->and(importRows($run))->toBe([
                2 => ['match', 'Already on file as Ada Lovelace, with the same legacy ID.'],
                3 => ['new', null],
            ]);

        runImport($run);

        expect(Constituent::query()->count())->toBe(2)
            ->and(Constituent::query()->where('last_name', 'Hopper')->sole()->externalReferences()->sole()->only(['source', 'external_id']))
            ->toBe(['source' => 'legacy_import:northwind', 'external_id' => 'N-2']);
    });
});

it('matches the columns of a file the system exported, when the file is said to come from it', function (string $referenceSource, array $mapping) {
    FakeImportSource::install();

    $run = app(StartImportAction::class)->handle(
        ImportType::Constituents,
        'northwind-export.csv',
        "Northwind No.,Given,Family,Contact 1,Email\n1042,Ada,Lovelace,ada@example.org,ada@work.example\n",
        referenceSource: $referenceSource,
    );

    expect($run->mapping)->toBe($mapping);
})->with([
    // The system's own header takes the email address, and the second column of addresses is counted beside it.
    'from Northwind Records' => ['legacy_import:northwind', [0 => 'legacy_id', 1 => 'first_name', 2 => 'last_name', 3 => 'email', 4 => 'other_emails']],
    'from nowhere in particular' => ['legacy_import', [4 => 'email']],
]);

describe('a run read from a source', function () {
    beforeEach(function () {
        FakeImportSource::install(northwindRecords());
    });

    it('has no columns to match', function () {
        $run = $this->start->handle(FakeImportSource::KEY, ImportType::Funds)->refresh();

        expect(fn () => app(SaveImportMappingAction::class)->reopen($run))
            ->toThrow(InvariantViolationException::class, 'The rows of this import were read from another system, named by field. There are no columns to match.')
            ->and($run->refresh()->status)->toBe(ImportRunStatus::Ready);
    });

    it('stays where it stands when its check stops, and is carried on from there', function () {
        Queue::fake();
        $run = $this->start->record(FakeImportSource::KEY, ImportType::Funds);
        $run->forceFill(['status' => ImportRunStatus::Checking])->save();
        $check = app(CheckImportRunAction::class);

        $run = $check->fail($run, 'The check stopped before it finished.');

        expect($run->only(['status', 'failure_reason']))->toBe(['status' => ImportRunStatus::Checking, 'failure_reason' => 'The check stopped before it finished.'])
            ->and($run->hasStopped())->toBeTrue()
            // A check that stopped does nothing until a person carries it on.
            ->and($check->handle($run)->failure_reason)->not->toBeNull();

        $run = $check->resume($run);

        expect($run->only(['status', 'failure_reason']))->toBe(['status' => ImportRunStatus::Checking, 'failure_reason' => null])
            ->and(fn () => $check->resume($run))->toThrow(InvariantViolationException::class, 'This import is not waiting to be checked.');
    });

    it('is discarded while it is still being read, with the rows it had staged', function () {
        Queue::fake();
        $run = $this->start->record(FakeImportSource::KEY, ImportType::Constituents);
        app(StageImportRunAction::class)->handle($run);

        $run = app(DiscardImportAction::class)->handle($run);

        expect($run->status)->toBe(ImportRunStatus::Canceled)
            ->and($run->rows()->count())->toBe(0)
            ->and(Constituent::query()->count())->toBe(0);
    });
});
