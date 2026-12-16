<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Enums\DuplicatePolicy;
use App\Enums\ImportRunStatus;
use App\Exceptions\InvariantViolationException;
use App\Jobs\ProcessImportRun;
use App\Models\ImportRun;
use App\Services\Imports\ImportRowCounts;
use Illuminate\Support\Facades\DB;

/**
 * Starts the import of a file that has been checked. The rows that passed
 * the check are imported on the queue, and the rows with problems are left
 * out.
 */
final class ConfirmImportAction
{
    /**
     * What a person is told who tries to start, continue, or discard one
     * run of a migration by itself.
     */
    public const string WITH_ITS_MIGRATION = 'This import is part of a migration. Start, carry on, or discard the migration, and this import follows.';

    public function __construct(
        private readonly ImportRowCounts $counts,
    ) {}

    /**
     * @param  bool  $forMigration  Whether the run's migration is asking. Such a run is started in its turn, and passed through when no row of it can be imported.
     *
     * @throws InvariantViolationException
     */
    public function handle(ImportRun $run, DuplicatePolicy $policy, bool $forMigration = false): ImportRun
    {
        $run = DB::transaction(function () use ($run, $policy, $forMigration): ImportRun {
            $run = ImportRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

            if ($run->belongsToMigration() !== $forMigration) {
                throw new InvariantViolationException(self::WITH_ITS_MIGRATION);
            }

            if ($run->status !== ImportRunStatus::Ready) {
                throw new InvariantViolationException('This import is not waiting to be started.');
            }

            if (! in_array($policy, DuplicatePolicy::for($run->type), true)) {
                throw new InvariantViolationException('A gift on file is never changed. Choose to skip the gifts already on file, or to import them again.');
            }

            if ($run->importableCount() === 0 && ! $forMigration) {
                throw new InvariantViolationException('No row passed the check, so there is nothing to import.');
            }

            $run->forceFill([
                'duplicate_policy' => $policy,
                'status' => ImportRunStatus::Importing,
                'row_cursor' => 0,
                'processed_count' => 0,
                'started_at' => now(),
            ])->save();

            return $run;
        });

        ProcessImportRun::dispatch($run)->afterCommit();

        return $run;
    }

    /**
     * Carry on with an import that stopped part of the way through. The
     * rows it already imported are passed over, and its counters go back
     * to the rows before the place it is carried on from.
     *
     * @throws InvariantViolationException
     */
    public function resume(ImportRun $run, bool $forMigration = false): ImportRun
    {
        $run = DB::transaction(function () use ($run, $forMigration): ImportRun {
            $run = ImportRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

            if ($run->belongsToMigration() !== $forMigration) {
                throw new InvariantViolationException(self::WITH_ITS_MIGRATION);
            }

            if ($run->status !== ImportRunStatus::Failed) {
                throw new InvariantViolationException('This import has not stopped.');
            }

            $run->forceFill([
                ...$this->counts->imported($run, throughRow: $run->row_cursor),
                'status' => ImportRunStatus::Importing,
                'failure_reason' => null,
                'finished_at' => null,
            ])->save();

            return $run;
        });

        ProcessImportRun::dispatch($run)->afterCommit();

        return $run;
    }
}
