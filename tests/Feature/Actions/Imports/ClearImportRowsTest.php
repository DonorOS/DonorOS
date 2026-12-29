<?php

declare(strict_types=1);

use App\Actions\Imports\ClearImportRowsAction;
use App\Enums\ImportMigrationStatus;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Models\ImportMigration;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Models\User;
use App\Services\Imports\ImportRunService;

/*
 * What a finished import read is cleared from its rows ninety days after
 * it finished. A row keeps its outcome and the record it became.
 */

const FILE_OF_TWO = "First Name,Last Name,Email\nAda,Lovelace,ada@example.org\nGrace,Hopper,grace at example\n";

/**
 * A run in a given state that ended long ago, with one row as it was read.
 */
function oldRun(ImportRunStatus $status, ?ImportMigration $migration = null): ImportRun
{
    $run = ImportRun::factory()->status($status)->create();
    $run->forceFill(['finished_at' => now()->subYear(), 'import_migration_id' => $migration?->id, 'position' => $migration === null ? null : 1])->save();
    ImportRunRow::factory()->create(['import_run_id' => $run->id, 'row_number' => 2, 'parsed' => ['first_name' => 'Ada']]);

    return $run;
}

beforeEach(function () {
    $this->travelTo('2026-06-01 09:00:00');
    defaultFund('General Operating Fund');
});

it('clears what a finished import read after ninety days, and keeps each row\'s outcome and record', function () {
    $run = runImport(checkImport(ImportType::Constituents, FILE_OF_TWO, by: User::factory()->create()));
    $outcomes = $run->rows()->orderBy('row_number')->pluck('status')->all();
    $made = $run->rows()->orderBy('row_number')->pluck('constituent_id')->all();

    $this->travel(ImportRun::ROWS_KEPT_DAYS)->days();
    expect(app(ClearImportRowsAction::class)->handle())->toBe(0)
        ->and($run->rows()->orderBy('row_number')->first()->cells)->toBe(['Ada', 'Lovelace', 'ada@example.org']);

    $this->travel(1)->days();
    expect(app(ClearImportRowsAction::class)->handle())->toBe(1);

    $rows = $run->rows()->orderBy('row_number')->get();

    expect($run->status)->toBe(ImportRunStatus::Finished)
        ->and($rows)->toHaveCount(2)
        ->and($rows->pluck('cells')->all())->toBe([[], []])
        ->and($rows->pluck('parsed')->all())->toBe([null, null])
        ->and($rows->pluck('message')->all())->toBe([null, null])
        ->and($rows->pluck('status')->all())->toBe($outcomes)
        ->and($rows->pluck('constituent_id')->all())->toBe($made)
        ->and($made[0])->not->toBeNull()
        ->and($run->refresh()->rows_cleared_at?->toDateString())->toBe(now()->toDateString())
        ->and($run->rowsKeptUntil())->toBeNull()
        ->and(app(ClearImportRowsAction::class)->handle())->toBe(0);
});

it('goes on saying how many constituents had more contact details than were imported', function () {
    $run = runImport(checkImport(
        ImportType::Constituents,
        "First Name,Last Name,Email,Email 2\nAda,Lovelace,ada@example.org,ada@work.example\nGrace,Hopper,grace@example.org,\n",
        by: User::factory()->create(),
    ));
    $counted = app(ImportRunService::class)->moreContactDetailsCount($run);

    $this->travel(ImportRun::ROWS_KEPT_DAYS + 1)->days();
    app(ClearImportRowsAction::class)->handle();

    expect($counted)->toBe(1)
        ->and($run->rows()->whereNotNull('parsed')->count())->toBe(0)
        ->and(app(ImportRunService::class)->moreContactDetailsCount($run->refresh()))->toBe(1);
});

it('leaves a run that can still be worked on as it was read', function (ImportRunStatus $status) {
    $run = oldRun($status);

    expect(app(ClearImportRowsAction::class)->handle())->toBe(0)
        ->and($run->rows()->sole()->parsed)->toBe(['first_name' => 'Ada'])
        ->and($run->refresh()->rowsAreCleared())->toBeFalse();
})->with([
    'waiting for its columns to be matched' => ImportRunStatus::Mapping,
    'checked and waiting to be imported' => ImportRunStatus::Ready,
    'stopped, and able to be carried on' => ImportRunStatus::Failed,
]);

it('clears a run of a migration only once the whole migration has ended', function () {
    $migration = ImportMigration::factory()->create();
    $migration->forceFill(['status' => ImportMigrationStatus::Importing])->save();
    $run = oldRun(ImportRunStatus::Finished, $migration);

    expect(app(ClearImportRowsAction::class)->handle())->toBe(0)
        ->and($run->rows()->sole()->cells)->not->toBe([]);

    $migration->forceFill(['status' => ImportMigrationStatus::Finished])->save();

    expect(app(ClearImportRowsAction::class)->handle())->toBe(1)
        ->and($run->rows()->sole()->cells)->toBe([])
        ->and($run->refresh()->rowsAreCleared())->toBeTrue();
});

it('says from the command line how many imports were cleared', function () {
    oldRun(ImportRunStatus::Finished);

    $this->artisan('donoros:prune-import-rows')
        ->expectsOutputToContain('What 1 import read more than 90 days ago was cleared.')
        ->assertSuccessful();
});
