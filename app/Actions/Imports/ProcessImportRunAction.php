<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Enums\ImportRowStatus;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Exceptions\InvariantViolationException;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Services\Imports\GiftRowParts;
use App\Services\Imports\ImportRowCounts;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Imports the rows of a run that passed its check, in the order of the
 * file, a slice at a time. Each row is imported in a transaction of its
 * own, so a row that is refused leaves the rest untouched, and its reason
 * is kept beside it.
 *
 * A row's record and what became of the row are saved together, under a
 * lock on the row. A row is therefore imported once, whether the run was
 * interrupted and continued or two workers took it up at the same moment.
 */
final class ProcessImportRunAction
{
    /**
     * The most rows one call imports. The job that calls it is short
     * enough for the queue never to hand it to a second worker.
     */
    public const int SLICE_ROWS = 250;

    private const int SLICE_SECONDS = 30;

    private const int PROGRESS_EVERY = 25;

    /**
     * The counter of the run that each outcome of a row adds to.
     */
    private const array COUNTERS = [
        ImportRowStatus::Created->value => 'created_count',
        ImportRowStatus::Updated->value => 'updated_count',
        ImportRowStatus::Skipped->value => 'skipped_count',
        ImportRowStatus::Failed->value => 'failed_count',
    ];

    public function __construct(
        private readonly ImportFundRowAction $funds,
        private readonly ImportCampaignRowAction $campaigns,
        private readonly ImportConstituentRowAction $constituents,
        private readonly ImportGiftRowAction $gifts,
        private readonly ImportNoteRowAction $notes,
        private readonly GiftRowParts $parts,
        private readonly ImportRowCounts $counts,
    ) {}

    /**
     * Import the next rows of the run. It is finished when none are left,
     * and is still importing when there are more to take up.
     *
     * The rows are taken from where the run stands. While it is importing,
     * the run's counters say what became of the rows up to there: each
     * slice adds what became of the rows it passed, whoever imported them.
     */
    public function handle(ImportRun $run, int $rows = self::SLICE_ROWS): ImportRun
    {
        $run = ImportRun::query()->whereKey($run->getKey())->firstOrFail();

        if ($run->status !== ImportRunStatus::Importing) {
            return $run;
        }

        $deadline = hrtime(true) + self::SLICE_SECONDS * 1_000_000_000;
        $done = array_map(intval(...), $run->only(array_values(self::COUNTERS)));
        $passed = 0;
        $lastRow = null;

        foreach ($run->rowsAhead()->limit(max(1, $rows))->get() as $row) {
            $status = $row->status->isImportable() ? $this->import($run, $row) : $row->status;
            $counter = self::COUNTERS[$status->value] ?? null;

            if ($counter !== null) {
                $done[$counter]++;
            }

            $lastRow = $row->row_number;

            if (++$passed % self::PROGRESS_EVERY === 0) {
                $this->passed($run, $lastRow, $done);
            }

            if (hrtime(true) >= $deadline) {
                break;
            }
        }

        return DB::transaction(function () use ($run, $lastRow, $done): ImportRun {
            $run = ImportRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

            if ($run->status !== ImportRunStatus::Importing) {
                return $run;
            }

            if ($lastRow !== null && $lastRow > $run->row_cursor) {
                $run->forceFill(['row_cursor' => $lastRow, ...$done, 'processed_count' => array_sum($done)]);
            }

            if ($run->rowsAhead()->doesntExist()) {
                $run->forceFill([
                    ...$this->counts->imported($run),
                    'status' => ImportRunStatus::Finished,
                    'finished_at' => now(),
                ]);
            }

            $run->save();

            return $run;
        });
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
                    ...$this->counts->imported($run),
                    'status' => ImportRunStatus::Failed,
                    'failure_reason' => $reason,
                    'finished_at' => now(),
                ])->save();
            }

            return $run;
        });
    }

    /**
     * Save how far the import has got and what it has done, unless another
     * worker has taken the run further.
     *
     * @param  array<string, int>  $done
     */
    private function passed(ImportRun $run, int $rowNumber, array $done): void
    {
        ImportRun::query()
            ->whereKey($run->getKey())
            ->where('status', ImportRunStatus::Importing)
            ->where('row_cursor', '<', $rowNumber)
            ->update(['row_cursor' => $rowNumber, ...$done, 'processed_count' => array_sum($done)]);
    }

    /**
     * Import a row, and save what became of it with the record. A row that
     * has been taken up since the slice was read is passed over. Either
     * way, what became of the row comes back.
     *
     * A gift is recorded once from every row that shares its ID. Those
     * rows are locked with the row and take what became of it, so that a
     * later one is passed over when the import reaches it.
     *
     * A rule that refuses the row gives its own reason. Anything else is
     * reported, and the row is told only that it was not saved.
     */
    private function import(ImportRun $run, ImportRunRow $row): ImportRowStatus
    {
        try {
            return DB::transaction(function () use ($run, $row): ImportRowStatus {
                $read = $row->status;
                $together = $this->parts->lockedWith($run, $row);
                $key = $row->getKey();
                $row = $together->first(fn (ImportRunRow $part): bool => $part->getKey() === $key)
                    ?? ImportRunRow::query()->whereKey($key)->lockForUpdate()->first();

                if ($row === null || ! $row->status->isImportable()) {
                    return $row->status ?? $read;
                }

                $outcome = match ($run->type) {
                    ImportType::Funds => $this->funds->handle($run, $row),
                    ImportType::Campaigns => $this->campaigns->handle($run, $row),
                    ImportType::Constituents => $this->constituents->handle($run, $row),
                    ImportType::Gifts => $this->gifts->handle($run, $row, $together),
                    ImportType::Notes => $this->notes->handle($run, $row),
                };

                foreach ($together->contains($row) ? $together : [$row] as $part) {
                    if ($part->status->isImportable()) {
                        $part->forceFill([
                            'status' => $outcome->status,
                            'message' => $outcome->message,
                            'constituent_id' => $outcome->constituentId ?? $part->constituent_id,
                            'gift_id' => $outcome->giftId,
                            'fund_id' => $outcome->fundId,
                            'campaign_id' => $outcome->campaignId,
                            'interaction_id' => $outcome->interactionId,
                        ])->save();
                    }
                }

                return $outcome->status;
            });
        } catch (InvariantViolationException $exception) {
            return $this->refuse($run, $row, $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);

            return $this->refuse($run, $row, 'Something unexpected kept this row from being imported. Nothing was saved for it.');
        }
    }

    /**
     * Mark a row that could not be imported, and the rows imported with
     * it, unless they have been taken up since. What became of the row
     * comes back.
     */
    private function refuse(ImportRun $run, ImportRunRow $row, string $reason): ImportRowStatus
    {
        $this->parts->refuse($run, $row, $reason);

        $taken = ImportRunRow::query()->whereKey($row->getKey())->first();

        return $taken === null ? $row->status : $taken->status;
    }
}
