<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Enums\ImportRowStatus;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Exceptions\InvariantViolationException;
use App\Jobs\CheckImportRun;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Services\Imports\Checks\CampaignRowCheck;
use App\Services\Imports\Checks\ConstituentRowCheck;
use App\Services\Imports\Checks\FundRowCheck;
use App\Services\Imports\Checks\GiftRowCheck;
use App\Services\Imports\Checks\NoteRowCheck;
use App\Services\Imports\Data\RowFinding;
use App\Services\Imports\ImportFieldCatalog;
use App\Services\Imports\ImportRowCounts;
use App\Services\Imports\ImportRowKeys;
use Illuminate\Support\Facades\DB;

/**
 * The dry run. Every row of the file is read, a slice at a time, and each
 * is found to be new, to match a record already on file, or to have a
 * problem, which is written beside the row in plain words. The only tables
 * written are the import's own: no constituent, household, address, or
 * gift is touched.
 *
 * What is found for a row is saved with the keys the rows after it will
 * look for, in one transaction and under a lock on the row. A row is
 * therefore checked once, whether a job was lost and the check carried on
 * or two workers took the run up at the same moment.
 */
final class CheckImportRunAction
{
    /**
     * The most rows one call checks. The job that calls it is short enough
     * for the queue never to hand it to a second worker.
     */
    public const int SLICE_ROWS = 2_000;

    private const int SLICE_SECONDS = 30;

    private const int PROGRESS_EVERY = 100;

    /**
     * The counter of the run that each finding adds to.
     */
    private const array COUNTERS = [
        ImportRowStatus::New->value => 'new_count',
        ImportRowStatus::Match->value => 'match_count',
        ImportRowStatus::Issue->value => 'issue_count',
    ];

    public function __construct(
        private readonly FundRowCheck $funds,
        private readonly CampaignRowCheck $campaigns,
        private readonly ConstituentRowCheck $constituents,
        private readonly GiftRowCheck $gifts,
        private readonly NoteRowCheck $notes,
        private readonly ImportFieldCatalog $catalog,
        private readonly ImportRowKeys $keys,
        private readonly ImportRowCounts $counts,
    ) {}

    /**
     * Check the next rows of the run. It is ready when none are left, and
     * is still being checked when there are more to read.
     *
     * The rows are taken from where the run stands, and a row finds an
     * earlier one through the keys kept for the run, so a slice does the
     * same work wherever in the run it is. While the check goes on, the
     * run's counters say what was found for the rows up to there.
     */
    public function handle(ImportRun $run, int $rows = self::SLICE_ROWS): ImportRun
    {
        $run = ImportRun::query()->whereKey($run->getKey())->firstOrFail();

        if ($run->status !== ImportRunStatus::Checking || $run->hasStopped()) {
            return $run;
        }

        $deadline = hrtime(true) + self::SLICE_SECONDS * 1_000_000_000;
        $columns = $run->columns();
        $width = count($run->headers);
        $legacyIdField = $this->catalog->legacyIdField($run->type);
        $found = array_map(intval(...), $run->only(array_values(self::COUNTERS)));
        $checked = 0;
        $lastRow = null;

        foreach ($run->rowsAhead()->limit(max(1, $rows))->get() as $row) {
            $status = $row->status === ImportRowStatus::Pending
                ? $this->check($run, $row, $columns, $width, $legacyIdField)
                : $row->status;
            $counter = self::COUNTERS[$status->value] ?? null;

            if ($counter !== null) {
                $found[$counter]++;
            }

            $lastRow = $row->row_number;

            if (++$checked % self::PROGRESS_EVERY === 0) {
                $this->passed($run, $lastRow, $found);
            }

            if (hrtime(true) >= $deadline) {
                break;
            }
        }

        return DB::transaction(function () use ($run, $lastRow, $found): ImportRun {
            $run = ImportRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

            if ($run->status !== ImportRunStatus::Checking) {
                return $run;
            }

            if ($lastRow !== null && $lastRow > $run->row_cursor) {
                $run->forceFill(['row_cursor' => $lastRow, ...$found, 'processed_count' => array_sum($found)]);
            }

            if ($run->rowsAhead()->doesntExist()) {
                $found = $this->counts->found($run);

                $this->keys->forget($run);

                $run->forceFill([
                    ...$found,
                    'processed_count' => array_sum($found),
                    'status' => ImportRunStatus::Ready,
                    'checked_at' => now(),
                ]);
            }

            $run->save();

            return $run;
        });
    }

    /**
     * Put a run whose check could not finish back where the check can be
     * asked for again: an uploaded file at its columns, and a run from a
     * source where it stands, since it has no columns to match.
     */
    public function fail(ImportRun $run, string $reason): ImportRun
    {
        return DB::transaction(function () use ($run, $reason): ImportRun {
            $run = ImportRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

            if ($run->status === ImportRunStatus::Checking) {
                $run->forceFill([
                    'failure_reason' => $reason,
                    ...($run->isFromSource() ? [] : ['status' => ImportRunStatus::Mapping]),
                ])->save();

                // A file's check begins again from its first row, and a source's is carried on.
                if (! $run->isFromSource()) {
                    $this->keys->forget($run);
                }
            }

            return $run;
        });
    }

    /**
     * Carry on the check of a run from a source that stopped. The rows it
     * had reached keep what was found for them.
     *
     * @throws InvariantViolationException
     */
    public function resume(ImportRun $run): ImportRun
    {
        $run = DB::transaction(function () use ($run): ImportRun {
            $run = ImportRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

            if ($run->status !== ImportRunStatus::Checking || ! $run->hasStopped()) {
                throw new InvariantViolationException('This import is not waiting to be checked.');
            }

            $run->forceFill(['failure_reason' => null])->save();

            return $run;
        });

        CheckImportRun::dispatch($run)->afterCommit();

        return $run;
    }

    /**
     * Save how far the check has got and what it has found, unless another
     * worker has taken the run further.
     *
     * @param  array<string, int>  $found
     */
    private function passed(ImportRun $run, int $rowNumber, array $found): void
    {
        ImportRun::query()
            ->whereKey($run->getKey())
            ->where('status', ImportRunStatus::Checking)
            ->where('row_cursor', '<', $rowNumber)
            ->update(['row_cursor' => $rowNumber, ...$found, 'processed_count' => array_sum($found)]);
    }

    /**
     * Check a row, and save what was found with the keys kept for the rows
     * after it. A row that has been checked since the slice was read is
     * passed over. Either way, what was found for the row comes back.
     *
     * @param  array<string, int>  $columns
     */
    private function check(ImportRun $run, ImportRunRow $row, array $columns, int $width, string $legacyIdField): ImportRowStatus
    {
        return DB::transaction(function () use ($run, $row, $columns, $width, $legacyIdField): ImportRowStatus {
            $read = $row->status;
            $row = ImportRunRow::query()->whereKey($row->getKey())->lockForUpdate()->first();

            if ($row === null || $row->status !== ImportRowStatus::Pending) {
                return $row->status ?? $read;
            }

            $finding = $this->finding($run, $row, $columns, $width);
            $legacyId = $finding->legacyId ?? $finding->values[$legacyIdField] ?? null;

            $row->forceFill([
                'status' => $finding->status,
                'message' => $finding->message,
                'parsed' => $finding->values,
                'source_id' => is_string($legacyId) ? ImportRunRow::sourceId($legacyId) : null,
                'constituent_id' => $finding->constituentId,
                'gift_id' => $finding->giftId,
                'fund_id' => $finding->fundId,
                'campaign_id' => $finding->campaignId,
                'interaction_id' => $finding->interactionId,
            ])->save();

            return $finding->status;
        });
    }

    /**
     * @param  array<string, int>  $columns
     */
    private function finding(ImportRun $run, ImportRunRow $row, array $columns, int $width): RowFinding
    {
        $cells = $row->cells;
        $fields = array_map(fn (int $column): string => $cells[$column] ?? '', $columns);

        if (array_filter(array_slice($cells, $width)) !== []) {
            $problem = 'This row has more values than the file has columns. A value with a comma in it may be missing its quotation marks.';

            // A gift is imported whole, so the gift this row is part of waits with it.
            return $run->type === ImportType::Gifts ? $this->gifts->unreadable($run, $row, $fields, $problem) : RowFinding::unread($problem);
        }

        return $this->checkFor($run->type)->handle($run, $row, $fields);
    }

    /**
     * The check for one kind of import.
     */
    private function checkFor(ImportType $type): FundRowCheck|CampaignRowCheck|ConstituentRowCheck|GiftRowCheck|NoteRowCheck
    {
        return match ($type) {
            ImportType::Funds => $this->funds,
            ImportType::Campaigns => $this->campaigns,
            ImportType::Constituents => $this->constituents,
            ImportType::Gifts => $this->gifts,
            ImportType::Notes => $this->notes,
        };
    }
}
