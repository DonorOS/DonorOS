<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Imports\Data\ImportOptionsData;
use App\Enums\ImportRunStatus;
use App\Exceptions\InvariantViolationException;
use App\Jobs\CheckImportRun;
use App\Models\ImportRun;
use App\Services\Imports\ImportFieldCatalog;
use App\Services\Imports\ImportRowKeys;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the field each column was matched to, and sends the file to be
 * checked. The check reads every row and writes to none of the records.
 */
final class SaveImportMappingAction
{
    public function __construct(
        private readonly ImportFieldCatalog $catalog,
        private readonly ImportRowKeys $keys,
    ) {}

    /**
     * @param  array<array-key, mixed>  $mapping  The field each column holds, by the column's position. A column left out is ignored.
     *
     * @throws InvariantViolationException
     */
    public function handle(ImportRun $run, array $mapping, ImportOptionsData $options): ImportRun
    {
        $mapping = array_map(strval(...), array_filter($mapping, fn (mixed $field): bool => is_string($field) && $field !== ''));
        ksort($mapping);

        $run = DB::transaction(function () use ($run, $mapping, $options): ImportRun {
            $run = $this->waiting($run);

            $this->catalog->validate($run->type, $mapping, count($run->headers));

            if ($options->defaultFund?->isArchived() === true) {
                throw new InvariantViolationException("{$options->defaultFund->name} is archived. Choose a fund that is in use.");
            }

            $run->rows()->update([
                'status' => 'pending', 'message' => null, 'parsed' => null, 'source_id' => null,
                'constituent_id' => null, 'gift_id' => null, 'fund_id' => null, 'campaign_id' => null,
            ]);

            $this->keys->forget($run);

            $run->forceFill([
                'mapping' => $mapping,
                'options' => $options->toArray(),
                'status' => ImportRunStatus::Checking,
                'row_cursor' => 0,
                'new_count' => 0,
                'match_count' => 0,
                'issue_count' => 0,
                'processed_count' => 0,
                'failure_reason' => null,
                'checked_at' => null,
            ])->save();

            return $run;
        });

        CheckImportRun::dispatch($run)->afterCommit();

        return $run;
    }

    /**
     * Go back from the check's findings to matching columns.
     *
     * @throws InvariantViolationException
     */
    public function reopen(ImportRun $run): ImportRun
    {
        return DB::transaction(function () use ($run): ImportRun {
            $run = $this->waiting($run);

            $run->forceFill(['status' => ImportRunStatus::Mapping])->save();

            return $run;
        });
    }

    /**
     * The run, locked, if nothing has been imported from it and nothing is
     * working on it.
     *
     * @throws InvariantViolationException
     */
    private function waiting(ImportRun $run): ImportRun
    {
        $run = ImportRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

        if ($run->isFromSource()) {
            throw new InvariantViolationException('The rows of this import were read from another system, named by field. There are no columns to match.');
        }

        if (! $run->status->isWaiting()) {
            throw new InvariantViolationException(match ($run->status) {
                ImportRunStatus::Checking => 'This file is being checked. Wait for the check to finish.',
                ImportRunStatus::Canceled => 'This import was discarded. Upload the file again to import it.',
                default => 'This import has already started, so its columns can no longer be changed.',
            });
        }

        return $run;
    }
}
