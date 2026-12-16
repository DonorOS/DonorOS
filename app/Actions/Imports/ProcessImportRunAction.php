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

    public function __construct(
        private readonly ImportFundRowAction $funds,
        private readonly ImportCampaignRowAction $campaigns,
        private readonly ImportConstituentRowAction $constituents,
        private readonly ImportGiftRowAction $gifts,
    ) {}

    /**
     * Import the next rows of the run. It is finished when none are left,
     * and is still importing when there are more to take up.
     */
    public function handle(ImportRun $run, int $rows = self::SLICE_ROWS): ImportRun
    {
        $run = ImportRun::query()->whereKey($run->getKey())->firstOrFail();

        if ($run->status !== ImportRunStatus::Importing) {
            return $run;
        }

        $deadline = hrtime(true) + self::SLICE_SECONDS * 1_000_000_000;
        $imported = 0;

        $slice = $run->rows()
            ->whereIn('status', ImportRowStatus::importableValues())
            ->orderBy('row_number')
            ->limit(max(1, $rows))
            ->get();

        foreach ($slice as $row) {
            $this->import($run, $row);

            if (++$imported % self::PROGRESS_EVERY === 0) {
                $run->forceFill($this->counts($run))->save();
            }

            if (hrtime(true) >= $deadline) {
                break;
            }
        }

        return DB::transaction(function () use ($run): ImportRun {
            $run = ImportRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

            if ($run->status !== ImportRunStatus::Importing) {
                return $run;
            }

            $isFinished = $run->rows()->whereIn('status', ImportRowStatus::importableValues())->doesntExist();

            $run->forceFill([
                ...$this->counts($run),
                ...($isFinished ? ['status' => ImportRunStatus::Finished, 'finished_at' => now()] : []),
            ])->save();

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
     * Import a row, and save what became of it with the record. A row that
     * has been taken up since the slice was read is passed over.
     *
     * A rule that refuses the row gives its own reason. Anything else is
     * reported, and the row is told only that it was not saved.
     */
    private function import(ImportRun $run, ImportRunRow $row): void
    {
        try {
            DB::transaction(function () use ($run, $row): void {
                $row = ImportRunRow::query()->whereKey($row->getKey())->lockForUpdate()->first();

                if ($row === null || ! $row->status->isImportable()) {
                    return;
                }

                $outcome = match ($run->type) {
                    ImportType::Funds => $this->funds->handle($run, $row),
                    ImportType::Campaigns => $this->campaigns->handle($run, $row),
                    ImportType::Constituents => $this->constituents->handle($run, $row),
                    ImportType::Gifts => $this->gifts->handle($run, $row),
                };

                $row->forceFill([
                    'status' => $outcome->status,
                    'message' => $outcome->message,
                    'constituent_id' => $outcome->constituentId ?? $row->constituent_id,
                    'gift_id' => $outcome->giftId,
                    'fund_id' => $outcome->fundId,
                    'campaign_id' => $outcome->campaignId,
                ])->save();
            });
        } catch (InvariantViolationException $exception) {
            $this->refuse($row, $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);

            $this->refuse($row, 'Something unexpected kept this row from being imported. Nothing was saved for it.');
        }
    }

    /**
     * Mark a row that could not be imported, unless it has been taken up
     * since.
     */
    private function refuse(ImportRunRow $row, string $reason): void
    {
        $outcome = ImportRowOutcome::failed($reason);

        ImportRunRow::query()
            ->whereKey($row->getKey())
            ->whereIn('status', ImportRowStatus::importableValues())
            ->update(['status' => $outcome->status->value, 'message' => $outcome->message, 'gift_id' => null, 'fund_id' => null, 'campaign_id' => null]);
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
