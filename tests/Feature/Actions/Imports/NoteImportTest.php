<?php

declare(strict_types=1);

use App\Actions\Imports\Migrations\ConfirmImportMigrationAction;
use App\Actions\Imports\Migrations\StartImportMigrationAction;
use App\Enums\DuplicatePolicy;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Enums\InteractionType;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\ImportRun;
use App\Models\Interaction;
use App\Models\User;
use App\Services\Imports\ImportRunService;
use Illuminate\Support\Carbon;
use Tests\Fixtures\FakeImportSource;

/*
 * A file of notes: the calls, meetings, emails, and notes another system
 * kept about constituents already on file. Each row is logged through
 * `LogInteractionAction`, as a note written here is.
 */

beforeEach(function () {
    $this->ada = importedDonor('C-1001', 'ada@example.org', ['first_name' => 'Ada', 'last_name' => 'Lovelace']);
});

it('checks a file without logging a single note', function () {
    $run = checkImport(ImportType::Notes, "Donor ID,Date,Subject,Note\nC-1001,3/15/2024,Lunch,Talked about the capital campaign.\n,3/16/2024,,Left a message.\n");

    expect($run->only(['status', 'new_count', 'issue_count']))->toBe(['status' => ImportRunStatus::Ready, 'new_count' => 1, 'issue_count' => 1])
        ->and($run->rows()->orderBy('row_number')->pluck('constituent_id')->all())->toBe([$this->ada->id, null])
        ->and(Interaction::query()->count())->toBe(0);
});

it('logs each row on the timeline of the constituent it is about', function () {
    $importer = User::factory()->create();

    $run = runImport(checkImport(ImportType::Notes, <<<'CSV'
        Note ID,Donor ID,Email,Date,Type,Subject,Note
        T-1,C-1001,,3/15/2024 2:30 PM,Phone Call,Thanked for the pledge,Will give again in the spring.
        T-2,,ADA@example.org,2024-04-01,,,Sent the annual report.
        T-3,C-1001,,4/9/24,Visit,Site visit,
        CSV, by: $importer));

    expect($run->only(['status', 'created_count', 'failed_count']))->toBe(['status' => ImportRunStatus::Finished, 'created_count' => 3, 'failed_count' => 0])
        ->and(Interaction::query()->orderBy('id')->get()->map(fn (Interaction $note): array => [
            $note->externalReferences()->where('source', 'legacy_import')->value('external_id'),
            $note->constituent_id,
            $note->type,
            $note->occurred_at?->toDateString(),
            $note->subject,
            $note->body,
            $note->created_by,
        ])->all())->toBe([
            ['T-1', $this->ada->id, InteractionType::Call, '2024-03-15', 'Thanked for the pledge', 'Will give again in the spring.', $importer->id],
            ['T-2', $this->ada->id, InteractionType::Note, '2024-04-01', null, 'Sent the annual report.', $importer->id],
            ['T-3', $this->ada->id, InteractionType::Meeting, '2024-04-09', 'Site visit', null, $importer->id],
        ])
        ->and(importRows($run)[2])->toBe(['created', 'Logged for Ada Lovelace.'])
        ->and($run->rows()->orderBy('row_number')->pluck('interaction_id')->all())->toBe(Interaction::query()->orderBy('id')->pluck('id')->all())
        ->and($run->rows()->pluck('constituent_id')->unique()->all())->toBe([$this->ada->id]);
});

it('reads the kind of contact a row gives', function (string $kind, InteractionType $type) {
    runImport(checkImport(ImportType::Notes, "Donor ID,Date,Type,Note\nC-1001,3/15/2024,{$kind},Spoke briefly.\n"));

    expect(Interaction::query()->sole()->type)->toBe($type);
})->with([
    ['call', InteractionType::Call],
    ['Telephone', InteractionType::Call],
    ['E-mail', InteractionType::Email],
    ['MEETING', InteractionType::Meeting],
    ['In person', InteractionType::Meeting],
    ['Memo', InteractionType::Note],
    ['', InteractionType::Note],
]);

it('sets a note aside with the reason, in plain words', function (string $row, string $issue) {
    $run = checkImport(ImportType::Notes, "Note ID,Donor ID,Email,Date,Type,Subject,Note\n{$row}\n");

    expect(importRows($run))->toBe([2 => ['issue', $issue]])
        ->and($run->importableCount())->toBe(0);
})->with([
    'nothing written' => ['T-1,C-1001,,3/15/2024,,,', 'This row has no note: its subject and its text are both blank.'],
    'no date' => ['T-1,C-1001,,,,,Spoke briefly.', 'This row has no date.'],
    'a date that is not one' => ['T-1,C-1001,,last spring,,,Spoke briefly.', '"last spring" is not a date DonorOS can read. Write it as 3/15/2024 or 2024-03-15.'],
    'a date in the future' => ['T-1,C-1001,,1/1/2099,,,Spoke briefly.', 'The date is in the future.'],
    'a kind of contact that is not one' => [
        'T-1,C-1001,,3/15/2024,Task,,Call her back.',
        '"Task" is not a kind of contact DonorOS knows. Use call, email, meeting, or note, or leave the column out and every row comes in as a note.',
    ],
    'no one it is about' => ['T-1,,,3/15/2024,,,Spoke briefly.', 'This row does not say whom the note is about: it has no legacy ID and no email address.'],
    'someone who is not on file' => ['T-1,C-9999,,3/15/2024,,,Spoke briefly.', 'No constituent has the legacy ID "C-9999". Import constituents first, or correct the ID.'],
    'an email address that is not one' => ['T-1,,ada at example,3/15/2024,,,Spoke briefly.', '"ada at example" is not an email address.'],
    'a subject too long to keep' => ['T-1,C-1001,,3/15/2024,,'.str_repeat('a', 256).',', 'The subject can be at most 255 characters. Put what is longer in the note itself.'],
]);

it('takes only a legacy ID as proof that a note is on file', function () {
    $csv = "Note ID,Donor ID,Date,Note\nT-1,C-1001,3/15/2024,Spoke briefly.\nT-1,C-1001,3/15/2024,Spoke briefly.\n,C-1001,3/15/2024,Spoke briefly.\n,C-1001,3/15/2024,Spoke briefly.\n";

    $run = checkImport(ImportType::Notes, $csv);

    expect(importRows($run))->toBe([
        2 => ['new', null],
        3 => ['match', 'The same as row 2 of this file.'],
        // Two notes about one person on one day are two notes, unless an ID says they are one.
        4 => ['new', null],
        5 => ['new', null],
    ]);

    expect(runImport($run)->only(['created_count', 'skipped_count']))->toBe(['created_count' => 3, 'skipped_count' => 1])
        ->and(Interaction::query()->count())->toBe(3);

    $again = checkImport(ImportType::Notes, $csv);

    expect(importRows($again)[2])->toBe(['match', 'Already on file, with the same legacy ID.'])
        ->and($again->rows()->where('row_number', 2)->sole()->only(['constituent_id', 'interaction_id']))->toBe([
            'constituent_id' => $this->ada->id,
            'interaction_id' => Interaction::query()->orderBy('id')->value('id'),
        ])
        ->and(DuplicatePolicy::for(ImportType::Notes))->toBe([DuplicatePolicy::Skip]);

    runImport($again);

    // The rows with an ID come in once. Those without come in each time the file does.
    expect(Interaction::query()->count())->toBe(5);
});

it('asks for the columns a note cannot do without', function (string $headers, string $refusal) {
    expect(fn () => checkImport(ImportType::Notes, "{$headers}\nx,y,z\n"))->toThrow(InvariantViolationException::class, $refusal)
        ->and(ImportRun::query()->sole()->status)->toBe(ImportRunStatus::Mapping);
})->with([
    'what was said' => ['Donor ID,Date,Type', 'Match a column to the note itself, or to its subject.'],
    'when' => ['Donor ID,Subject,Note', 'Match a column to the date of the note.'],
    'about whom' => ['Date,Subject,Note', 'Match a column that says whom a note is about: the constituent\'s legacy ID, or their email address.'],
]);

it('reads day and month in the order the dates of the file show', function () {
    $run = runImport(checkImport(ImportType::Notes, "Donor ID,Date,Note\nC-1001,25/03/2024,First.\nC-1001,04/03/2024,Second.\n"));

    expect($run->created_count)->toBe(2)
        ->and(Interaction::query()->orderBy('id')->get()->map(fn (Interaction $note): ?string => $note->occurred_at?->toDateString())->all())->toBe(['2024-03-25', '2024-03-04']);
});

it('says what a row is about by its subject, or by how its text begins', function () {
    $run = checkImport(ImportType::Notes, "Donor ID,Date,Subject,Note\nC-1001,3/15/2024,Lunch,Talked.\nC-1001,3/16/2024,,".str_repeat('Long ', 20)."\n");
    $rows = $run->rows()->orderBy('row_number')->get();

    expect(app(ImportRunService::class)->summary($run, $rows[0]))->toBe('Lunch')
        ->and(app(ImportRunService::class)->summary($run, $rows[1]))->toBe(rtrim(str_repeat('Long ', 12)).'...');
});

describe('in a migration', function () {
    /**
     * @return array<string, list<array<string, mixed>>>
     */
    function notesToMigrate(): array
    {
        return [
            ImportType::Constituents->value => [
                ['legacy_id' => 'N-1', 'first_name' => 'Mary', 'last_name' => 'Somerville'],
                ['legacy_id' => 'N-2', 'email' => 'nameless@example.org'],
            ],
            ImportType::Notes->value => [
                ['legacy_id' => 'T-1', 'constituent_legacy_id' => 'N-1', 'occurred_on' => '2024-03-16', 'type' => 'meeting', 'subject' => 'Coffee', 'body' => 'Wants to hear about the scholarship fund.'],
                ['legacy_id' => 'T-2', 'constituent_legacy_id' => 'N-2', 'occurred_on' => '2024-03-17', 'body' => 'Returned mail.'],
                ['legacy_id' => 'T-3', 'constituent_legacy_id' => 'N-404', 'occurred_on' => '2024-03-18', 'body' => 'Wrong number.'],
                ['constituent_legacy_id' => 'N-1', 'occurred_on' => '2024-03-19', 'body' => 'No ID.'],
                ['legacy_id' => 'T-1', 'constituent_legacy_id' => 'N-1', 'occurred_on' => '2024-03-16', 'body' => 'The same note, sent twice.'],
            ],
        ];
    }

    it('finds whom a note is about among the constituents still to come, and imports the notes after them', function () {
        Carbon::setTestNow('2024-06-01 09:00:00');
        FakeImportSource::install(notesToMigrate());
        $admin = User::factory()->create();

        $migration = app(StartImportMigrationAction::class)->handle(FakeImportSource::KEY, [ImportType::Notes, ImportType::Constituents], startedBy: $admin)->refresh();
        $notes = $migration->runs()->where('type', ImportType::Notes)->sole();

        expect($migration->runs->map(fn (ImportRun $run): string => $run->type->value)->all())->toBe(['constituents', 'notes'])
            ->and(importRows($notes))->toBe([
                1 => ['new', null],
                2 => ['issue', 'The constituent, "N-2", is on row 2 of the constituents, and that row has a problem. This note can be imported once that row is.'],
                3 => ['issue', 'The constituent, "N-404", is not among the constituents of this migration, and is not on file.'],
                4 => ['issue', 'This note has no ID from the system it comes from. Without one it could not be told from a copy of itself if the migration were run again.'],
                5 => ['match', 'The same as row 1 of these notes.'],
            ])
            ->and(Interaction::query()->count())->toBe(0);

        app(ConfirmImportMigrationAction::class)->handle($migration);

        $mary = Constituent::query()->where('last_name', 'Somerville')->sole();

        expect(Interaction::query()->sole()->only(['constituent_id', 'type', 'subject', 'body', 'created_by']))->toBe([
            'constituent_id' => $mary->id,
            'type' => InteractionType::Meeting,
            'subject' => 'Coffee',
            'body' => 'Wants to hear about the scholarship fund.',
            'created_by' => $admin->id,
        ])
            ->and(importRows($notes->refresh())[5])->toBe(['skipped', 'Already on file.']);
    });

    it('says so when the constituent a note is about was refused at the import', function () {
        FakeImportSource::install(notesToMigrate());

        $migration = app(StartImportMigrationAction::class)->handle(FakeImportSource::KEY, [ImportType::Constituents, ImportType::Notes], startedBy: User::factory()->create());

        Constituent::creating(fn () => throw new InvariantViolationException('No new records this week.'));

        app(ConfirmImportMigrationAction::class)->handle($migration);

        expect(importRows($migration->runs()->where('type', ImportType::Notes)->sole())[1])
            ->toBe(['failed', 'The constituent, "N-1", was not imported, so this note was not either.'])
            ->and(Interaction::query()->count())->toBe(0);
    });
});
