<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Imports\Data\ImportRowOutcome;
use App\Enums\ImportRowStatus;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Exceptions\InvariantViolationException;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Imports the rows of a run that passed its check, in the order of the
 * file. Each row is imported in a transaction of its own, so a row that is
 * refused leaves the rest untouched, and its reason is kept beside it. A
 * row already imported is not taken up again, so a run that was interrupted
 * can be continued.
 */
final class ProcessImportRunAction
{
    private const int PROGRESS_EVERY = 25;

    public function __construct(
        private readonly ImportConstituentRowAction $constituents,
        private readonly ImportGiftRowAction $gifts,
    ) {}

    public function handle(ImportRun $run): ImportRun
    {
        $run = ImportRun::query()->whereKey($run->getKey())->firstOrFail();

        if ($run->status !== ImportRunStatus::Importing) {
            return $run;
        }

        $imported = 0;

        $run->rows()
            ->whereIn('status', ImportRowStatus::importableValues())
            ->chunkById(200, function (Collection $rows) use ($run, &$imported): void {
                foreach ($rows as $row) {
                    $outcome = $this->import($run, $row);

                    $row->forceFill([
                        'status' => $outcome->status,
                        'message' => $outcome->message,
                        'constituent_id' => $outcome->constituentId ?? $row->constituent_id,
                        'gift_id' => $outcome->giftId,
                    ])->save();

                    if (++$imported % self::PROGRESS_EVERY === 0) {
                        $run->forceFill($this->counts($run))->save();
                    }
                }
            });

        $run->forceFill([...$this->counts($run), 'status' => ImportRunStatus::Finished, 'finished_at' => now()])->save();

        return $run;
    }

    /**
     * Mark a run as stopped when its job could not finish. What it imported
     * before stopping stays imported.
     */
    public function fail(ImportRun $run, string $reason): ImportRun
    {
        return DB::transaction(function () use ($run, $reason): ImportRun {
            $run = ImportRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

            if ($run->status === ImportRunStatus::Importing) {
                $run->forceFill([
                    ...$this->counts($run),
                    'status' => ImportRunStatus::Failed,
                    'failure_reason' => $reason,
                    'finished_at' => now(),
                ])->save();
            }

            return $run;
        });
    }

    /**
     * Import a row and say what became of it. A rule that refuses the row
     * gives its own reason. Anything else is reported, and the row is told
     * only that it was not saved.
     */
    private function import(ImportRun $run, ImportRunRow $row): ImportRowOutcome
    {
        try {
            return $run->type === ImportType::Constituents
                ? $this->constituents->handle($run, $row)
                : $this->gifts->handle($run, $row);
        } catch (InvariantViolationException $exception) {
            return ImportRowOutcome::failed($exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);

            return ImportRowOutcome::failed('Something unexpected kept this row from being imported. Nothing was saved for it.');
        }
    }

    /**
     * What the import has done so far, counted from its rows.
     *
     * @return array<string, int>
     */
    private function counts(ImportRun $run): array
    {
        $byStatus = $run->rows()->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');
        $count = fn (ImportRowStatus $status): int => (int) ($byStatus[$status->value] ?? 0);

        return [
            'created_count' => $count(ImportRowStatus::Created),
            'updated_count' => $count(ImportRowStatus::Updated),
            'skipped_count' => $count(ImportRowStatus::Skipped),
            'failed_count' => $count(ImportRowStatus::Failed),
            'processed_count' => $count(ImportRowStatus::Created) + $count(ImportRowStatus::Updated)
                + $count(ImportRowStatus::Skipped) + $count(ImportRowStatus::Failed),
        ];
    }
}
