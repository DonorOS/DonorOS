<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Enums\ImportMigrationStatus;
use App\Enums\ImportRunStatus;
use App\Models\ImportRun;
use App\Services\Imports\ImportRunService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Clears what a finished import read from its rows, once the run has been
 * finished for `ImportRun::ROWS_KEPT_DAYS` days. A row keeps its number,
 * what became of it, and the record it made or matched. Its cells, what
 * the check read them as, and the note about it, which may name a person
 * or quote a cell, are let go, so that a copy of an old file does not stay
 * in the database for good.
 *
 * Only a finished run is cleared. One that stopped can still be carried
 * on, one that waits on a person has not been imported, and a run of a
 * migration waits for the whole migration to end.
 */
final class ClearImportRowsAction
{
    /**
     * Rows are cleared in slices of their numbers, so no one statement
     * holds the table long.
     */
    private const int SLICE = 5_000;

    public function __construct(
        private readonly ImportRunService $runs,
    ) {}

    /**
     * @return int How many runs were cleared.
     */
    public function handle(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $cleared = 0;

        $due = ImportRun::query()
            ->where('status', ImportRunStatus::Finished)
            ->whereNull('rows_cleared_at')
            ->where('finished_at', '<', $now->subDays(ImportRun::ROWS_KEPT_DAYS))
            ->where(fn (Builder $query) => $query
                ->whereNull('import_migration_id')
                ->orWhereHas('migration', fn (Builder $migration) => $migration
                    ->whereIn('status', [ImportMigrationStatus::Finished, ImportMigrationStatus::Canceled])));

        foreach ($due->orderBy('id')->pluck('id') as $id) {
            $cleared += $this->clear((int) $id, $now) ? 1 : 0;
        }

        return $cleared;
    }

    /**
     * A run that is interrupted is not marked, and is cleared from the
     * start the next time, which changes nothing a second time: the count
     * taken from its rows is taken once.
     */
    private function clear(int $runId, CarbonImmutable $now): bool
    {
        $run = ImportRun::query()->find($runId);

        if ($run === null) {
            return false;
        }

        // What the import's page goes on saying is counted from the rows while they still hold it.
        if ($run->more_contact_details_count === null) {
            $run->forceFill(['more_contact_details_count' => $this->runs->moreContactDetailsCount($run)])->save();
        }

        $last = (int) DB::table('import_run_rows')->where('import_run_id', $runId)->max('row_number');

        for ($from = 0; $from < $last; $from += self::SLICE) {
            DB::table('import_run_rows')
                ->where('import_run_id', $runId)
                ->where('row_number', '>', $from)
                ->where('row_number', '<=', $from + self::SLICE)
                ->update(['cells' => '[]', 'parsed' => null, 'message' => null]);
        }

        return DB::transaction(function () use ($runId, $now): bool {
            $run = ImportRun::query()->whereKey($runId)->lockForUpdate()->first();

            if ($run === null || $run->status !== ImportRunStatus::Finished || $run->rowsAreCleared()) {
                return false;
            }

            $run->forceFill(['rows_cleared_at' => $now])->save();

            return true;
        });
    }
}
