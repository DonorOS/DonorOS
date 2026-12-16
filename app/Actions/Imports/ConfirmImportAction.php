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
    public function __construct(
        private readonly ImportRowCounts $counts,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(ImportRun $run, DuplicatePolicy $policy): ImportRun
    {
        $run = DB::transaction(function () use ($run, $policy): ImportRun {
            $run = ImportRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

            if ($run->status !== ImportRunStatus::Ready) {
                throw new InvariantViolationException('This import is not waiting to be started.');
            }

            if (! in_array($policy, DuplicatePolicy::for($run->type), true)) {
                throw new InvariantViolationException('A gift on file is never changed. Choose to skip the gifts already on file, or to import them again.');
            }

            if ($run->importableCount() === 0) {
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
    public function resume(ImportRun $run): ImportRun
    {
        $run = DB::transaction(function () use ($run): ImportRun {
            $run = ImportRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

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
