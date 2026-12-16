<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\ImportType;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Services\Imports\Data\SiblingRow;

/**
 * Lets the check of a migration be one dry run across its runs.
 *
 * A gift names its donor, its fund, and its campaign by the identifiers
 * they have in the system they come from. While the migration is checked,
 * none of them is on file yet: each is a row of an earlier run, waiting to
 * be imported. This finds that row by the identifier the check kept for
 * it, so that the gift is found to be new when the row passed, and to have
 * a problem when the row has one.
 *
 * It answers only about the check. When the import reaches a row, each
 * record it names is found again among the records on file.
 */
final class SiblingRowResolver
{
    /**
     * The run of each kind in a migration, as it was looked up.
     *
     * @var array<string, int|null>
     */
    private array $runs = [];

    /**
     * Whether the run's migration brings over records of a kind, so that
     * a record the run names may be waiting among their rows.
     */
    public function brings(ImportRun $run, ImportType $type): bool
    {
        return $this->run($run, $type) !== null;
    }

    /**
     * The row that holds the record with a legacy identifier, in the run
     * of that kind in the same migration. When several rows give the
     * identifier, one that passed its check is the row that counts.
     *
     * Null when there is nothing to go by: the run is in no migration,
     * the migration brings over no records of that kind, or none of them
     * has the identifier.
     */
    public function find(ImportRun $run, ImportType $type, string $legacyId): ?SiblingRow
    {
        $sibling = $this->run($run, $type);

        if ($sibling === null) {
            return null;
        }

        $rows = ImportRunRow::query()
            ->where('import_run_id', $sibling)
            ->where('source_id', ImportRunRow::sourceId($legacyId))
            ->orderBy('row_number')
            ->limit(25)
            ->get(['id', 'row_number', 'status']);

        $passed = $rows->first(fn (ImportRunRow $row): bool => $row->status->isImportable());
        $row = $passed ?? $rows->first();

        return $row === null ? null : new SiblingRow($type, $row->row_number, $passed !== null);
    }

    private function run(ImportRun $run, ImportType $type): ?int
    {
        if ($run->import_migration_id === null) {
            return null;
        }

        return $this->runs["{$run->import_migration_id}:{$type->value}"] ??= ImportRun::query()
            ->where('import_migration_id', $run->import_migration_id)
            ->where('type', $type)
            ->whereKeyNot($run->getKey())
            ->value('id');
    }
}
