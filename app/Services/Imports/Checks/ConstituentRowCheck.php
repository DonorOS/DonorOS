<?php

declare(strict_types=1);

namespace App\Services\Imports\Checks;

use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Services\Imports\ConstituentRowInterpreter;
use App\Services\Imports\Data\RowFinding;
use App\Services\Imports\ImportMatcher;
use App\Services\Imports\ImportRowKeys;

/**
 * Checks one row of a constituent import: whether it can be read, and
 * whether it describes a constituent on file or an earlier row.
 */
final class ConstituentRowCheck
{
    public function __construct(
        private readonly ConstituentRowInterpreter $interpreter,
        private readonly ImportMatcher $matcher,
        private readonly ImportRowKeys $rows,
    ) {}

    /**
     * @param  array<string, string>  $fields  The row's value for each matched field.
     */
    public function handle(ImportRun $run, ImportRunRow $row, array $fields): RowFinding
    {
        $parsed = $this->interpreter->interpret($fields);

        if ($parsed->hasIssues()) {
            return RowFinding::issue(implode(' ', $parsed->issues), $parsed->values);
        }

        if ($run->belongsToMigration()) {
            return $this->inMigration($run, $row, $parsed->values);
        }

        $match = $this->matcher->constituent($parsed->values, $run->reference_source);
        $keys = $this->matcher->constituentKeys($parsed->values);
        $earlierRow = $this->rows->earlierRow($run, $row->row_number, ...$keys);

        $this->rows->remember($run, $row->row_number, ...$keys);

        return match (true) {
            $match !== null => RowFinding::onFile(
                "Already on file as {$match->constituent->display_name}, with the same {$match->by}.",
                $parsed->values,
                $match->constituent,
            ),
            $earlierRow !== null => RowFinding::onFile("The same as row {$earlierRow} of this file.", $parsed->values),
            default => RowFinding::fresh($parsed->values),
        };
    }

    /**
     * A row of a migration. A migration creates every constituent its
     * source holds, and takes only a legacy identifier as proof that one
     * is already on file: two people are never folded into one on a
     * resemblance. A row that looks like someone on file is new, and says
     * whom it looks like.
     *
     * @param  array<string, mixed>  $values
     */
    private function inMigration(ImportRun $run, ImportRunRow $row, array $values): RowFinding
    {
        $legacyId = $values['legacy_id'] ?? null;

        if (! is_string($legacyId)) {
            return RowFinding::issue('This record has no ID from the system it comes from. Without one it could not be told from a copy of itself if the migration were run again.', $values);
        }

        $match = $this->matcher->constituent($values, $run->reference_source);
        $earlierRow = $this->rows->earlierRow($run, $row->row_number, "id:{$legacyId}");

        $this->rows->remember($run, $row->row_number, "id:{$legacyId}");

        return match (true) {
            $match?->isCertain === true => RowFinding::onFile("Already on file as {$match->constituent->display_name}, with the same legacy ID.", $values, $match->constituent),
            $earlierRow !== null => RowFinding::onFile("The same as row {$earlierRow} of these constituents.", $values),
            $match !== null => RowFinding::lookAlike("Looks like {$match->constituent->display_name}, who is on file with the same {$match->by}. Comes in as a record of its own, for you to compare under likely duplicates.", $values),
            default => RowFinding::fresh($values),
        };
    }
}
