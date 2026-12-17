<?php

declare(strict_types=1);

use App\Actions\Imports\DiscardImportAction;
use App\Actions\Imports\StageImportRunAction;
use App\Actions\Imports\StartSourceImportAction;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Exceptions\ImportSourceChangedException;
use App\Exceptions\ImportSourceUnavailableException;
use App\Exceptions\InvariantViolationException;
use App\Jobs\CheckImportRun;
use App\Jobs\StageImportRun;
use App\Models\Constituent;
use App\Models\ImportRun;
use App\Services\Imports\ImportSourceManager;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\Extensions\RecordsWrites;
use Tests\Fixtures\FakeImportSource;

/*
 * Reading a run's rows from its source. A page's rows are saved with the
 * cursor for the page after it, so reading can stop anywhere and be carried
 * on without a row staged twice or left out.
 */

/**
 * Five people as Northwind Records holds them.
 *
 * @return list<array<string, mixed>>
 */
function northwindPeople(): array
{
    return [
        ['legacy_id' => 'N-1', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.org'],
        ['legacy_id' => 'N-2', 'first_name' => 'Grace', 'last_name' => 'Hopper', 'email' => 'grace@example.org'],
        ['legacy_id' => 'N-3', 'first_name' => 'Alan', 'last_name' => 'Turing'],
        ['legacy_id' => 'N-4', 'first_name' => 'Katherine', 'last_name' => 'Johnson', 'email' => null],
        ['legacy_id' => 'N-5', 'first_name' => 'Edsger', 'last_name' => 'Dijkstra', 'email' => 'edsger@example.org'],
    ];
}

/**
 * A run of Northwind's people that is recorded and not yet read.
 */
function northwindRun(): ImportRun
{
    return app(StartSourceImportAction::class)->record(FakeImportSource::KEY, ImportType::Constituents);
}

/**
 * The cells of each staged row, by row number.
 *
 * @return array<int, list<string>>
 */
function stagedCells(ImportRun $run): array
{
    return $run->rows()->orderBy('row_number')->pluck('cells', 'row_number')->all();
}

beforeEach(function () {
    $this->northwind = FakeImportSource::install([ImportType::Constituents->value => northwindPeople()]);
    $this->stage = app(StageImportRunAction::class);
});

it('reads a page at a time, and keeps each page\'s rows with the cursor for the next', function () {
    Queue::fake();
    $run = northwindRun();

    $run = $this->stage->handle($run);

    expect($run->only(['status', 'row_count', 'source_cursor', 'staged_at']))
        ->toBe(['status' => ImportRunStatus::Staging, 'row_count' => 2, 'source_cursor' => ['offset' => 2], 'staged_at' => null])
        ->and(stagedCells($run))->toBe([1 => ['N-1', 'Ada', 'Lovelace', 'ada@example.org'], 2 => ['N-2', 'Grace', 'Hopper', 'grace@example.org']]);

    $run = $this->stage->handle($run);

    expect($run->only(['status', 'row_count', 'source_cursor']))->toBe(['status' => ImportRunStatus::Staging, 'row_count' => 4, 'source_cursor' => ['offset' => 4]]);
    Queue::assertNotPushed(CheckImportRun::class);

    $run = $this->stage->handle($run);

    // The last page has no cursor of its own, and the run goes on to its check.
    expect($run->only(['status', 'row_count', 'source_cursor']))->toBe(['status' => ImportRunStatus::Checking, 'row_count' => 5, 'source_cursor' => null])
        ->and($run->staged_at)->not->toBeNull()
        // A value the source left out, or gave as null, is a blank.
        ->and(stagedCells($run)[3])->toBe(['N-3', 'Alan', 'Turing', ''])
        ->and(stagedCells($run)[4])->toBe(['N-4', 'Katherine', 'Johnson', ''])
        ->and(array_column($this->northwind->asked, 1))->toBe([null, ['offset' => 2], ['offset' => 4]]);

    Queue::assertPushed(CheckImportRun::class, fn (CheckImportRun $job): bool => $job->run->is($run));
    Queue::assertPushed(CheckImportRun::class, 1);

    // A run that has been read is not read again.
    expect($this->stage->handle($run)->row_count)->toBe(5)
        ->and($this->northwind->asked)->toHaveCount(3);
});

it('writes to nothing but the import while it reads', function () {
    Queue::fake();
    $run = northwindRun();

    $written = RecordsWrites::during(function () use ($run) {
        $this->stage->handle($run);
        $this->stage->handle($run);
        $this->stage->handle($run);
    });

    expect(array_values(array_unique($written)))->toEqualCanonicalizing(['import_runs', 'import_run_rows'])
        ->and(Constituent::query()->count())->toBe(0);
});

it('keeps how many records the source says it holds, when it says', function (bool $saysTotal, ?int $total) {
    Queue::fake();
    $this->northwind->saysTotal = $saysTotal;

    expect($this->stage->handle(northwindRun())->sourceTotal())->toBe($total);
})->with([
    'a source that counts its records' => [true, 5],
    'a source that does not' => [false, null],
]);

it('adds up what the source read and left out, page by page', function () {
    Queue::fake();
    $this->northwind->leftOut = [ImportType::Constituents->value => ['private notes' => 2, 'merged contacts' => 0, ' archived lists ' => 1]];
    $run = northwindRun();

    $this->stage->handle($run);
    $this->stage->handle($run);
    $run = $this->stage->handle($run);

    expect($run->status)->toBe(ImportRunStatus::Checking)
        // A count of none is not kept, and what is counted is kept without the spaces around it,
        // listed by name in one order on every database.
        ->and($run->leftOut())->toBe(['archived lists' => 3, 'private notes' => 6]);
});

it('takes a whole number as its digits, and text without the spaces around it', function () {
    Queue::fake();
    FakeImportSource::install([ImportType::Constituents->value => [['legacy_id' => 1042, 'first_name' => '  Ada ', 'last_name' => 'Lovelace']]]);

    expect(stagedCells($this->stage->handle(northwindRun())))->toBe([1 => ['1042', 'Ada', 'Lovelace']]);
});

describe('a source that cannot be read', function () {
    it('leaves the run where it stands with the reason, and carries on without repeating a row', function () {
        Queue::fake();
        $run = northwindRun();
        $this->stage->handle($run);

        $this->northwind->failNext(new ImportSourceUnavailableException('Northwind Records is not answering. Try again in a few minutes.'));

        expect(fn () => $this->stage->handle($run))->toThrow(ImportSourceUnavailableException::class);

        $run->refresh();

        expect($run->only(['status', 'row_count', 'source_cursor', 'failure_reason']))->toBe([
            'status' => ImportRunStatus::Staging,
            'row_count' => 2,
            'source_cursor' => ['offset' => 2],
            'failure_reason' => 'Northwind Records is not answering. Try again in a few minutes.',
        ])
            ->and($run->hasStopped())->toBeTrue();
    });

    it('is read to the end once a person carries on', function () {
        $run = northwindRun();
        $this->northwind->failNext(new ImportSourceUnavailableException('Northwind Records is not answering.'));

        (new StageImportRun($run))->handle($this->stage);

        expect($run->refresh()->hasStopped())->toBeTrue()
            ->and($run->row_count)->toBe(0);

        $run = $this->stage->resume($run)->refresh();

        expect($run->only(['status', 'row_count', 'failure_reason', 'new_count']))
            ->toBe(['status' => ImportRunStatus::Ready, 'row_count' => 5, 'failure_reason' => null, 'new_count' => 5])
            ->and($run->rows()->pluck('row_number')->all())->toBe([1, 2, 3, 4, 5])
            ->and(array_column(stagedCells($run), 0))->toBe(['N-1', 'N-2', 'N-3', 'N-4', 'N-5']);
    });

    it('is asked again when it says how long to wait, a few times and no more', function (?int $retryAfter, int $waits, ?int $delay) {
        Queue::fake();
        $run = northwindRun();
        $this->northwind->failNext(new ImportSourceUnavailableException('Northwind Records asked DonorOS to slow down.', $retryAfter));

        (new StageImportRun($run, $waits))->handle($this->stage);

        expect($run->refresh()->failure_reason)->toBe('Northwind Records asked DonorOS to slow down.');

        $delay === null
            ? Queue::assertNothingPushed()
            : Queue::assertPushed(StageImportRun::class, fn (StageImportRun $job): bool => $job->delay === $delay && $job->waits === $waits + 1 && $job->run->is($run));
    })->with([
        'thirty seconds' => [30, 0, 30],
        'the fifth time in a row' => [30, 4, 30],
        'the sixth time in a row' => [30, 5, null],
        'longer than the job will wait on its own' => [3_600, 0, null],
        'no word on how long' => [null, 0, null],
    ]);

    it('says so when the extension that reads it is no longer enabled', function () {
        $run = northwindRun();
        app()->forgetInstance(ImportSourceManager::class);

        $run = app(StageImportRunAction::class)->handle($run);

        expect($run->only(['status', 'row_count']))->toBe(['status' => ImportRunStatus::Staging, 'row_count' => 0])
            ->and($run->failure_reason)->toBe('The extension that reads from this source is not installed or not enabled. Enable it, and carry on.');
    });
});

describe('two workers handed the same page', function () {
    it('stage it once', function () {
        Queue::fake();
        $run = northwindRun();
        $other = app(StageImportRunAction::class);
        $asked = 0;

        // While the first worker waits on the source, a second reads the same page and saves it.
        $this->northwind->whileAsked = function () use ($run, $other, &$asked): void {
            if (++$asked === 1) {
                $other->handle($run);
            }
        };

        $run = $this->stage->handle($run);

        expect($run->only(['row_count', 'source_cursor']))->toBe(['row_count' => 2, 'source_cursor' => ['offset' => 2]])
            ->and(stagedCells($run))->toHaveCount(2);
    });

    it('stage nothing for a run that was discarded while the source was asked', function () {
        Queue::fake();
        $run = northwindRun();

        $this->northwind->whileAsked = fn () => app(DiscardImportAction::class)->handle($run);

        $run = $this->stage->handle($run);

        expect($run->only(['status', 'row_count']))->toBe(['status' => ImportRunStatus::Canceled, 'row_count' => 0])
            ->and($run->rows()->count())->toBe(0);
    });
});

describe('a source that breaks its word', function () {
    it('stops on a value that is not text, an amount as a float most of all', function () {
        Queue::fake();
        FakeImportSource::install([ImportType::Gifts->value => [['constituent_legacy_id' => 'N-1', 'amount' => 12.5, 'gift_date' => '2024-03-15']]]);
        $run = app(StartSourceImportAction::class)->record(FakeImportSource::KEY, ImportType::Gifts);

        expect(fn () => $this->stage->handle($run))
            ->toThrow(LogicException::class, 'The source [northwind] gave [amount] as float. A source gives every value as text.')
            ->and($run->rows()->count())->toBe(0);
    });

    it('stops on a count of what it left out that DonorOS cannot keep', function (array $leftOut) {
        Queue::fake();
        $this->northwind->leftOut = [ImportType::Constituents->value => $leftOut];
        $run = northwindRun();

        expect(fn () => $this->stage->handle($run))
            ->toThrow(LogicException::class, 'The source [northwind] said it left out records in a way DonorOS cannot keep.')
            ->and($run->rows()->count())->toBe(0);
    })->with([
        'a count below zero' => [['private notes' => -1]],
        'a blank description' => [['  ' => 2]],
        'a description longer than a few words' => [[str_repeat('private notes ', 8) => 2]],
    ]);

    it('stops when it gives back the cursor it was asked with', function () {
        Queue::fake();
        FakeImportSource::install([ImportType::Constituents->value => northwindPeople()], pageSize: 0);
        $run = northwindRun();
        $this->stage->handle($run);

        expect(fn () => $this->stage->handle($run))->toThrow(LogicException::class, 'it would never reach its last page');
    });

    it('is reported, and leaves the run to be carried on with a reason that is safe to show', function () {
        Exceptions::fake();
        $run = northwindRun();

        (new StageImportRun($run))->failed(new LogicException('The source [northwind] gave [amount] as float.'));

        Exceptions::assertReported(LogicException::class);

        expect($run->refresh()->only(['status', 'failure_reason']))->toBe([
            'status' => ImportRunStatus::Staging,
            'failure_reason' => 'Reading stopped before it finished. Nothing was imported. Carry on to pick up where it left off.',
        ]);
    });
});

describe('a source whose records changed while it was read', function () {
    it('lets go of what was read, and waits to be read again from the start', function () {
        Queue::fake();
        $this->northwind->leftOut = [ImportType::Constituents->value => ['private notes' => 1]];
        $run = northwindRun();
        $this->stage->handle($run);
        $this->stage->handle($run);
        $this->northwind->failNext(new ImportSourceChangedException('Northwind Records said it holds 5 people, and 4 were read.'));

        $written = RecordsWrites::during(function () use (&$run) {
            $run = $this->stage->handle($run);
        });

        expect($run->only(['status', 'row_count', 'source_cursor', 'failure_reason']))->toBe([
            'status' => ImportRunStatus::Staging,
            'row_count' => 0,
            'source_cursor' => null,
            'failure_reason' => 'Northwind Records said it holds 5 people, and 4 were read. What was read has been let go. Carry on to read it again from the start.',
        ])
            ->and($run->hasStopped())->toBeTrue()
            ->and($run->rows()->count())->toBe(0)
            ->and($run->sourceTotal())->toBeNull()
            ->and($run->leftOut())->toBe([])
            ->and(array_values(array_unique($written)))->toEqualCanonicalizing(['import_runs', 'import_run_rows']);

        $this->stage->resume($run);
        Queue::assertPushed(StageImportRun::class, 1);

        $this->stage->handle($run);
        $this->stage->handle($run);
        $run = $this->stage->handle($run);

        // Read again from the start, each record once.
        expect($run->only(['status', 'row_count']))->toBe(['status' => ImportRunStatus::Checking, 'row_count' => 5])
            ->and(array_column(stagedCells($run), 0))->toBe(['N-1', 'N-2', 'N-3', 'N-4', 'N-5'])
            ->and($run->leftOut())->toBe(['private notes' => 3])
            ->and(array_column($this->northwind->asked, 1))->toBe([null, ['offset' => 2], ['offset' => 4], null, ['offset' => 2], ['offset' => 4]]);
    });

    it('queues no more reading until a person carries on', function () {
        Queue::fake();
        $run = northwindRun();
        $this->northwind->failNext(new ImportSourceChangedException('Northwind Records said it holds 5 people, and 6 were read.'));

        (new StageImportRun($run))->handle($this->stage);

        Queue::assertNothingPushed();
        expect($run->refresh()->hasStopped())->toBeTrue()
            ->and($this->northwind->asked)->toHaveCount(1);
    });

    it('leaves alone a run that was discarded while the source was asked', function () {
        Queue::fake();
        $run = northwindRun();
        $this->stage->handle($run);
        $this->northwind->whileAsked = fn () => app(DiscardImportAction::class)->handle($run->refresh());
        $this->northwind->failNext(new ImportSourceChangedException('Northwind Records said it holds 5 people, and 4 were read.'));

        $run = $this->stage->handle($run);

        expect($run->only(['status', 'failure_reason']))->toBe(['status' => ImportRunStatus::Canceled, 'failure_reason' => null]);
    });
});

it('carries on only a run whose reading stopped', function () {
    Queue::fake();
    $run = northwindRun();

    expect(fn () => $this->stage->resume($run))->toThrow(InvariantViolationException::class, 'This import is not waiting to be read.');
});
