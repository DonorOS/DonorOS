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
 * The dry run. Every row of the file is read, and each is found to be new,
 * to match a record already on file, or to have a problem, which is written
 * beside the row in plain words. The only tables written are the import's
 * own: no constituent, household, address, or gift is touched.
 */
final class CheckImportRunAction
{
    private const int PROGRESS_EVERY = 100;

    public function __construct(
        private readonly ConstituentRowInterpreter $constituents,
        private readonly GiftRowInterpreter $gifts,
        private readonly ImportMatcher $matcher,
        private readonly MoneyService $money,
        private readonly OrganizationSettingsService $settings,
    ) {}

    public function handle(ImportRun $run): ImportRun
    {
        $run = ImportRun::query()->whereKey($run->getKey())->firstOrFail();

        if ($run->status !== ImportRunStatus::Checking) {
            return $run;
        }

        $counts = ['new_count' => 0, 'match_count' => 0, 'issue_count' => 0];
        $columns = $run->columns();
        $width = count($run->headers);
        $seen = [];
        $checked = 0;

        foreach ($run->rows()->orderBy('row_number')->lazy() as $row) {
            [$status, $message, $parsed, $constituentId, $giftId] = $this->check($run, $row, $columns, $width, $seen);

            $row->forceFill([
                'status' => $status,
                'message' => $message,
                'parsed' => $parsed,
                'constituent_id' => $constituentId,
                'gift_id' => $giftId,
            ])->save();

            $counts[match ($status) {
                ImportRowStatus::New => 'new_count',
                ImportRowStatus::Match => 'match_count',
                default => 'issue_count',
            }]++;

            if (++$checked % self::PROGRESS_EVERY === 0) {
                $run->forceFill(['processed_count' => $checked])->save();
            }
        }

        return DB::transaction(function () use ($run, $counts, $checked): ImportRun {
            $run = ImportRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

            if ($run->status === ImportRunStatus::Checking) {
                $run->forceFill([...$counts, 'processed_count' => $checked, 'status' => ImportRunStatus::Ready, 'checked_at' => now()])->save();
            }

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
            ? $this->checkConstituent($row, $parsed, $seen)
            : $this->checkGift($row, $parsed, $seen);
    }

    /**
     * @param  array<string, int>  $seen
     * @return array{ImportRowStatus, string|null, array<string, mixed>, int|null, null}
     */
    private function checkConstituent(ImportRunRow $row, ParsedRow $parsed, array &$seen): array
    {
        $match = $this->matcher->constituent($parsed->values);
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
    private function checkGift(ImportRunRow $row, ParsedRow $parsed, array &$seen): array
    {
        $values = $parsed->values;
        $donor = $this->matcher->donor($values);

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

        $match = $this->matcher->gift($donor, $values);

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
