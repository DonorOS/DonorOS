<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Enums\ImportRunStatus;
use App\Exceptions\InvariantViolationException;
use App\Models\ImportRun;
use App\Services\Imports\ImportRowKeys;
use Illuminate\Support\Facades\DB;

/**
 * Sets aside an import that has not started. The run stays in the history
 * as discarded, and the rows staged for it are removed.
 */
final class DiscardImportAction
{
    public function __construct(
        private readonly ImportRowKeys $keys,
    ) {}

    /**
     * @param  bool  $forMigration  Whether the run's migration is being discarded. Its runs go with it wherever they stand, a check under way included: the job finds the run discarded and stops.
     *
     * @throws InvariantViolationException
     */
    public function handle(ImportRun $run, bool $forMigration = false): ImportRun
    {
        return DB::transaction(function () use ($run, $forMigration): ImportRun {
            $run = ImportRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

            if ($run->belongsToMigration() !== $forMigration) {
                throw new InvariantViolationException(ConfirmImportAction::WITH_ITS_MIGRATION);
            }

            if ($forMigration ? $run->started_at !== null : ! $run->canBeDiscarded()) {
                throw new InvariantViolationException(
                    $run->status === ImportRunStatus::Checking
                        ? 'This file is being checked. Wait for the check to finish.'
                        : 'This import has already started, so it cannot be discarded.',
                );
            }

            $run->rows()->delete();
            $this->keys->forget($run);
            $run->forceFill(['status' => ImportRunStatus::Canceled, 'finished_at' => now()])->save();

            return $run;
        });
    }
}
