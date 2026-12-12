<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Enums\ImportRunStatus;
use App\Exceptions\InvariantViolationException;
use App\Models\ImportRun;
use Illuminate\Support\Facades\DB;

/**
 * Sets aside an import that has not started. The run stays in the history
 * as discarded, and the rows staged for it are removed.
 */
final class DiscardImportAction
{
    /**
     * @throws InvariantViolationException
     */
    public function handle(ImportRun $run): ImportRun
    {
        return DB::transaction(function () use ($run): ImportRun {
            $run = ImportRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

            if (! $run->status->isWaiting()) {
                throw new InvariantViolationException(
                    $run->status === ImportRunStatus::Checking
                        ? 'This file is being checked. Wait for the check to finish.'
                        : 'This import has already started, so it cannot be discarded.',
                );
            }

            $run->rows()->delete();
            $run->forceFill(['status' => ImportRunStatus::Canceled, 'finished_at' => now()])->save();

            return $run;
        });
    }
}
