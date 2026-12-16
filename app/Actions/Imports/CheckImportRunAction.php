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
use App\Services\Imports\Data\RowFinding;
use Illuminate\Support\Facades\DB;

/**
 * The dry run. Every row of the file is read, a slice at a time, and each
 * is found to be new, to match a record already on file, or to have a
 * problem, which is written beside the row in plain words. The only tables
 * written are the import's own: no constituent, household, address, or
 * gift is touched.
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

    public function __construct(
        private readonly FundRowCheck $funds,
        private readonly CampaignRowCheck $campaigns,
        private readonly ConstituentRowCheck $constituents,
        private readonly GiftRowCheck $gifts,
    ) {}

    /**
     * Check the next rows of the run. It is ready when none are left, and
     * is still being checked when there are more to read.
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
        $seen = $this->seen($run);
        $before = $run->processed_count;
        $checked = 0;

        $slice = $run->rows()
            ->where('status', ImportRowStatus::Pending)
            ->orderBy('row_number')
            ->limit(max(1, $rows))
            ->get();

        foreach ($slice as $row) {
            $finding = $this->check($run, $row, $columns, $width, $seen);

            $row->forceFill([
                'status' => $finding->status,
                'message' => $finding->message,
                'parsed' => $finding->values,
                'constituent_id' => $finding->constituentId,
                'gift_id' => $finding->giftId,
                'fund_id' => $finding->fundId,
                'campaign_id' => $finding->campaignId,
            ])->save();

            if (++$checked % self::PROGRESS_EVERY === 0) {
                $run->forceFill(['processed_count' => $before + $checked])->save();
            }

            if (hrtime(true) >= $deadline) {
                break;
            }
        }

        return DB::transaction(function () use ($run): ImportRun {
            $run = ImportRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

            if ($run->status !== ImportRunStatus::Checking) {
                return $run;
            }

            $counts = $this->counts($run);

            $run->forceFill([
                ...$counts,
                'processed_count' => $counts['new_count'] + $counts['match_count'] + $counts['issue_count'],
                ...($run->rows()->where('status', ImportRowStatus::Pending)->doesntExist()
                    ? ['status' => ImportRunStatus::Ready, 'checked_at' => now()]
                    : []),
            ])->save();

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
     * What the check has found so far, counted from the run's rows.
     *
     * @return array{new_count: int, match_count: int, issue_count: int}
     */
    private function counts(ImportRun $run): array
    {
        $byStatus = $run->rows()->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'new_count' => (int) ($byStatus[ImportRowStatus::New->value] ?? 0),
            'match_count' => (int) ($byStatus[ImportRowStatus::Match->value] ?? 0),
            'issue_count' => (int) ($byStatus[ImportRowStatus::Issue->value] ?? 0),
        ];
    }

    /**
     * The row each key was first seen on, among the rows already checked,
     * so that a later slice still knows the rows before it.
     *
     * @return array<string, int>
     */
    private function seen(ImportRun $run): array
    {
        $seen = [];

        $earlier = $run->rows()
            ->whereIn('status', [ImportRowStatus::New, ImportRowStatus::Match])
            ->lazyById(1_000, 'row_number');

        $check = $this->checkFor($run->type);

        foreach ($earlier as $row) {
            foreach ($check->keys($row->parsed ?? []) as $key) {
                $seen[$key] ??= $row->row_number;
            }
        }

        return $seen;
    }

    /**
     * @param  array<string, int>  $columns
     * @param  array<string, int>  $seen  The row each key was first seen on, added to as rows pass.
     */
    private function check(ImportRun $run, ImportRunRow $row, array $columns, int $width, array &$seen): RowFinding
    {
        $cells = $row->cells;

        if (array_filter(array_slice($cells, $width)) !== []) {
            return RowFinding::issue('This row has more values than the file has columns. A value with a comma in it may be missing its quotation marks.');
        }

        $fields = array_map(fn (int $column): string => $cells[$column] ?? '', $columns);

        return $this->checkFor($run->type)->handle($run, $row, $fields, $seen);
    }

    /**
     * The check for one kind of import.
     */
    private function checkFor(ImportType $type): FundRowCheck|CampaignRowCheck|ConstituentRowCheck|GiftRowCheck
    {
        return match ($type) {
            ImportType::Funds => $this->funds,
            ImportType::Campaigns => $this->campaigns,
            ImportType::Constituents => $this->constituents,
            ImportType::Gifts => $this->gifts,
        };
    }
}
