<?php

declare(strict_types=1);

namespace App\Services\Imports\Checks;

use App\Enums\ConstituentType;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Services\Imports\ConstituentRowInterpreter;
use App\Services\Imports\Data\RowFinding;
use App\Services\Imports\ImportMatcher;
use App\Services\Imports\ImportRowKeys;

/**
 * Checks one row of a constituent import: whether it can be read, and
 * whether it describes a constituent on file or an earlier row. A person's
 * row that names an organization the import will not find says so, to be
 * counted. The person is imported all the same.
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

        $values = [...$parsed->values, 'affiliation_left_out' => $this->leavesAffiliationOut($run, $row, $parsed->values) ? true : null];

        if ($run->belongsToMigration()) {
            return $this->inMigration($run, $row, $values);
        }

        $match = $this->matcher->constituent($values, $run->reference_source);
        $keys = $this->matcher->constituentKeys($values);
        $earlierRow = $this->rows->earlierRow($run, $row->row_number, ...$keys);

        $this->rows->remember($run, $row->row_number, ...$keys);

        return match (true) {
            $match !== null => RowFinding::onFile(
                "Already on file as {$match->constituent->display_name}, with the same {$match->by}.",
                $values,
                $match->constituent,
            ),
            $earlierRow !== null => RowFinding::onFile("The same as row {$earlierRow} of this file.", $values),
            default => RowFinding::fresh($values),
        };
    }

    /**
     * Whether a person's row names an organization that is neither on file
     * nor on an earlier row, which will be on file when the import reaches
     * this one.
     *
     * @param  array<string, mixed>  $values
     */
    private function leavesAffiliationOut(ImportRun $run, ImportRunRow $row, array $values): bool
    {
        if (! is_string($this->matcher->affiliatedOrganization($values, $run->reference_source))) {
            return false;
        }

        $earlierRow = $this->rows->earlierRow($run, $row->row_number, (string) $this->matcher->affiliatedOrganizationKey($values));

        return $earlierRow === null || $run->rows()
            ->where('row_number', $earlierRow)
            ->where('parsed->type', ConstituentType::Organization->value)
            ->doesntExist();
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

        $this->rows->remember($run, $row->row_number, ...$this->matcher->constituentKeys($values));

        return match (true) {
            $match?->isCertain === true => RowFinding::onFile("Already on file as {$match->constituent->display_name}, with the same legacy ID.", $values, $match->constituent),
            $earlierRow !== null => RowFinding::onFile("The same as row {$earlierRow} of these constituents.", $values),
            $match !== null => RowFinding::lookAlike("Looks like {$match->constituent->display_name}, who is on file with the same {$match->by}. Comes in as a record of its own, for you to compare under likely duplicates.", $values),
            default => RowFinding::fresh($values),
        };
    }
}
