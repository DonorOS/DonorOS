<?php

declare(strict_types=1);

namespace App\Services\Imports\Checks;

use App\Enums\ConstituentType;
use App\Enums\ImportRowStatus;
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

        return is_string($values['legacy_id'] ?? null)
            ? $this->numbered($run, $row, $values, $values['legacy_id'])
            : $this->unnumbered($run, $row, $values);
    }

    /**
     * A row of an uploaded file that has no legacy ID. It is the record on
     * file it resembles, or the earlier row it resembles.
     *
     * @param  array<string, mixed>  $values
     */
    private function unnumbered(ImportRun $run, ImportRunRow $row, array $values): RowFinding
    {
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
     * A row of an uploaded file that has a legacy ID of its own. The file
     * numbers its records apart, so the row is not a record or a row that
     * has another ID, however alike the two are: it comes in as a record
     * of its own, with a note saying what it looks like.
     *
     * It is still taken for a record that has no ID from the file, such as
     * one entered by hand, which then keeps the row's ID. Only one row is:
     * a second row with another ID that resembles the same record is
     * numbered apart from the first.
     *
     * @param  array<string, mixed>  $values
     */
    private function numbered(ImportRun $run, ImportRunRow $row, array $values, string $legacyId): RowFinding
    {
        $match = $this->matcher->constituent($values, $run->reference_source);
        $keys = $this->matcher->constituentKeys($values);
        $idKey = "id:{$legacyId}";
        $onFile = $match !== null && ! $match->hasAnotherId ? $match : null;
        $taken = $onFile === null || $onFile->isCertain ? null : "taken:constituent:{$onFile->constituent->id}";
        $earlier = $this->rows->earlierRows($run, $row->row_number, ...$keys, ...array_filter([$taken]));

        if ($onFile?->isCertain === true || isset($earlier[$idKey])) {
            $this->rows->remember($run, $row->row_number, ...$keys);

            return $onFile?->isCertain === true
                ? RowFinding::onFile("Already on file as {$onFile->constituent->display_name}, with the same legacy ID.", $values, $onFile->constituent)
                : RowFinding::onFile("The same as row {$earlier[$idKey]} of this file.", $values);
        }

        $name = $match?->constituent->display_name;

        if ($onFile !== null && $taken !== null && ! isset($earlier[$taken])) {
            $this->rows->remember($run, $row->row_number, ...$keys, ...[$taken]);

            return RowFinding::onFile("Already on file as {$name}, with the same {$onFile->by}.", $values, $onFile->constituent);
        }

        $alike = $this->alikeRows($run, $row, array_diff_key($earlier, [$idKey => true, (string) $taken => true]));

        if ($alike['same'] !== null) {
            $this->rows->remember($run, $row->row_number, ...$keys, ...["taken:row:{$alike['same']}"]);

            return RowFinding::onFile("The same as row {$alike['same']} of this file.", $values);
        }

        $this->rows->remember($run, $row->row_number, ...$keys);

        $looksLike = match (true) {
            $onFile !== null => "{$name}, who is on file with the same {$onFile->by}. Row {$earlier[$taken]} of this file is taken for them and has another legacy ID.",
            $match !== null => "{$name}, who is on file with the same {$match->by} and another legacy ID.",
            default => $alike['apart'],
        };

        return $looksLike === null
            ? RowFinding::fresh($values)
            : RowFinding::lookAlike("Looks like {$looksLike} Comes in as a record of its own. Compare the two after the import, and merge them if they are one.", $values);
    }

    /**
     * What the earlier rows a numbered row resembles are to it. A row
     * without an ID that will become a record is the same record, unless
     * an earlier numbered row is already taken for it. A row with another
     * ID is a look-alike, and so is one that is taken.
     *
     * @param  array<string, int>  $earlier  The earlier row that shares each of the row's keys.
     * @return array{same: int|null, apart: string|null} The row it is the same as, or failing that, the words for the row it only looks like.
     */
    private function alikeRows(ImportRun $run, ImportRunRow $row, array $earlier): array
    {
        $numbers = array_values(array_unique($earlier));

        if ($numbers === []) {
            return ['same' => null, 'apart' => null];
        }

        $rows = $run->rows()->whereIn('row_number', $numbers)->get()->keyBy('row_number');
        $taken = $this->rows->earlierRows($run, $row->row_number, ...array_map(fn (int $number): string => "taken:row:{$number}", $numbers));
        $apart = null;

        foreach ($numbers as $number) {
            $other = $rows->get($number);

            if (is_string($other?->parsed['legacy_id'] ?? null)) {
                $apart ??= "row {$number} of this file, which has another legacy ID.";
            } elseif ($other?->status === ImportRowStatus::New && isset($taken["taken:row:{$number}"])) {
                $apart ??= "row {$number} of this file. Row {$taken["taken:row:{$number}"]} is taken for it and has another legacy ID.";
            } elseif ($other?->status === ImportRowStatus::New) {
                return ['same' => $number, 'apart' => null];
            }
        }

        return ['same' => null, 'apart' => $apart];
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
