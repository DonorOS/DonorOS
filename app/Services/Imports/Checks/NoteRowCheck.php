<?php

declare(strict_types=1);

namespace App\Services\Imports\Checks;

use App\Enums\ImportType;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Services\Imports\Data\RowFinding;
use App\Services\Imports\ImportMatcher;
use App\Services\Imports\ImportRowKeys;
use App\Services\Imports\NoteRowInterpreter;
use App\Services\Imports\SiblingRowResolver;

/**
 * Checks one row of an import of notes: whether it can be read, whom it
 * is about, and whether the note is already on file. Only a legacy ID
 * makes a note the same as one on file: two notes about one person on one
 * day are two notes.
 */
final class NoteRowCheck
{
    public function __construct(
        private readonly NoteRowInterpreter $interpreter,
        private readonly ImportMatcher $matcher,
        private readonly ImportRowKeys $rows,
        private readonly SiblingRowResolver $siblings,
    ) {}

    /**
     * @param  array<string, string>  $fields  The row's value for each matched field.
     */
    public function handle(ImportRun $run, ImportRunRow $row, array $fields): RowFinding
    {
        $parsed = $this->interpreter->interpret($fields, $run);
        $values = $parsed->values;

        if ($parsed->hasIssues()) {
            return RowFinding::issue(implode(' ', $parsed->issues), $values);
        }

        $source = $run->reference_source;
        $legacyId = $values['legacy_id'] ?? null;

        if ($run->belongsToMigration() && ! is_string($legacyId)) {
            return RowFinding::issue('This note has no ID from the system it comes from. Without one it could not be told from a copy of itself if the migration were run again.', $values);
        }

        if (is_string($legacyId)) {
            $onFile = $this->matcher->note($legacyId, $source);
            $earlierRow = $this->rows->earlierRow($run, $row->row_number, "id:{$legacyId}");

            $this->rows->remember($run, $row->row_number, "id:{$legacyId}");

            if ($onFile !== null) {
                return RowFinding::onFile('Already on file, with the same legacy ID.', $values, $onFile->constituent, $onFile);
            }

            if ($earlierRow !== null) {
                return RowFinding::onFile("The same as row {$earlierRow} of ".($run->belongsToMigration() ? 'these notes.' : 'this file.'), $values);
            }
        }

        $about = $this->matcher->donor($values, $source, byIdAlone: $run->belongsToMigration());

        if (is_string($about)) {
            // In a migration the constituent may be a row of the constituents, checked and not yet imported.
            $waiting = $this->siblings->waiting($run, ImportType::Constituents, $values['constituent_legacy_id'] ?? null, 'constituent', 'note');

            return $waiting === true ? RowFinding::fresh($values) : RowFinding::issue($waiting ?? $about, $values);
        }

        return RowFinding::fresh($values, $about);
    }
}
