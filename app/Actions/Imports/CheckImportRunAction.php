<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Enums\ImportRowStatus;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Services\Imports\ConstituentRowInterpreter;
use App\Services\Imports\Data\ParsedRow;
use App\Services\Imports\GiftRowInterpreter;
use App\Services\Imports\ImportMatcher;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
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
        private readonly ConstituentRowInterpreter $constituents,
        private readonly GiftRowInterpreter $gifts,
        private readonly ImportMatcher $matcher,
        private readonly MoneyService $money,
        private readonly OrganizationSettingsService $settings,
    ) {}

    /**
     * Check the next rows of the run. It is ready when none are left, and
     * is still being checked when there are more to read.
     */
    public function handle(ImportRun $run, int $rows = self::SLICE_ROWS): ImportRun
    {
        $run = ImportRun::query()->whereKey($run->getKey())->firstOrFail();

        if ($run->status !== ImportRunStatus::Checking) {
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
            [$status, $message, $parsed, $constituentId, $giftId] = $this->check($run, $row, $columns, $width, $seen);

            $row->forceFill([
                'status' => $status,
                'message' => $message,
                'parsed' => $parsed,
                'constituent_id' => $constituentId,
                'gift_id' => $giftId,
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
     * asked for again.
     */
    public function fail(ImportRun $run, string $reason): ImportRun
    {
        return DB::transaction(function () use ($run, $reason): ImportRun {
            $run = ImportRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

            if ($run->status === ImportRunStatus::Checking) {
                $run->forceFill(['status' => ImportRunStatus::Mapping, 'failure_reason' => $reason])->save();
            }

            return $run;
        });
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

        foreach ($earlier as $row) {
            $values = $row->parsed ?? [];
            $legacyId = $values['legacy_gift_id'] ?? null;

            $keys = match (true) {
                $run->type === ImportType::Constituents => $this->matcher->constituentKeys($values),
                is_string($legacyId) => ["gift:{$legacyId}"],
                default => [],
            };

            foreach ($keys as $key) {
                $seen[$key] ??= $row->row_number;
            }
        }

        return $seen;
    }

    /**
     * @param  array<string, int>  $columns
     * @param  array<string, int>  $seen  The row each key was first seen on, added to as rows pass.
     * @return array{ImportRowStatus, string|null, array<string, mixed>|null, int|null, int|null}
     */
    private function check(ImportRun $run, ImportRunRow $row, array $columns, int $width, array &$seen): array
    {
        $cells = $row->cells;

        if (array_filter(array_slice($cells, $width)) !== []) {
            return [
                ImportRowStatus::Issue,
                'This row has more values than the file has columns. A value with a comma in it may be missing its quotation marks.',
                null, null, null,
            ];
        }

        $fields = array_map(fn (int $column): string => $cells[$column] ?? '', $columns);
        $parsed = $run->type === ImportType::Constituents
            ? $this->constituents->interpret($fields)
            : $this->gifts->interpret($fields, $run);

        if ($parsed->hasIssues()) {
            return [ImportRowStatus::Issue, implode(' ', $parsed->issues), $parsed->values, null, null];
        }

        return $run->type === ImportType::Constituents
            ? $this->checkConstituent($run, $row, $parsed, $seen)
            : $this->checkGift($run, $row, $parsed, $seen);
    }

    /**
     * @param  array<string, int>  $seen
     * @return array{ImportRowStatus, string|null, array<string, mixed>, int|null, null}
     */
    private function checkConstituent(ImportRun $run, ImportRunRow $row, ParsedRow $parsed, array &$seen): array
    {
        $match = $this->matcher->constituent($parsed->values, $run->reference_source);
        $keys = $this->matcher->constituentKeys($parsed->values);
        $earlierRow = null;

        foreach ($keys as $key) {
            $earlierRow ??= $seen[$key] ?? null;
            $seen[$key] ??= $row->row_number;
        }

        return match (true) {
            $match !== null => [
                ImportRowStatus::Match,
                "Already on file as {$match->constituent->display_name}, with the same {$match->by}.",
                $parsed->values, $match->constituent->id, null,
            ],
            $earlierRow !== null => [
                ImportRowStatus::Match,
                "The same as row {$earlierRow} of this file.",
                $parsed->values, null, null,
            ],
            default => [ImportRowStatus::New, null, $parsed->values, null, null],
        };
    }

    /**
     * @param  array<string, int>  $seen
     * @return array{ImportRowStatus, string|null, array<string, mixed>, int|null, int|null}
     */
    private function checkGift(ImportRun $run, ImportRunRow $row, ParsedRow $parsed, array &$seen): array
    {
        $values = $parsed->values;
        $donor = $this->matcher->donor($values, $run->reference_source);

        if (is_string($donor)) {
            return [ImportRowStatus::Issue, $donor, $values, null, null];
        }

        $legacyId = $values['legacy_gift_id'] ?? null;

        if (is_string($legacyId)) {
            $earlierRow = $seen["gift:{$legacyId}"] ?? null;
            $seen["gift:{$legacyId}"] ??= $row->row_number;

            if ($earlierRow !== null) {
                return [ImportRowStatus::Issue, "Gift ID \"{$legacyId}\" is also on row {$earlierRow} of this file. Each gift needs an ID of its own.", $values, $donor->id, null];
            }
        }

        $match = $this->matcher->gift($donor, $values, $run->reference_source);

        if ($match === null) {
            return [ImportRowStatus::New, null, $values, $donor->id, null];
        }

        $amount = $this->money->format($match->gift->amount_cents, $this->settings->currency());

        return [
            ImportRowStatus::Match,
            $match->isCertain
                ? "Already on file as gift {$match->gift->id}, with the same legacy ID."
                : "Already on file as gift {$match->gift->id}: {$amount} from {$donor->display_name} on {$match->gift->gift_date->format('n/j/Y')}.",
            $values, $donor->id, $match->gift->id,
        ];
    }
}
