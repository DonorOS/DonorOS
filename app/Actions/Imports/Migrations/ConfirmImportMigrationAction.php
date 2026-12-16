<?php

declare(strict_types=1);

namespace App\Actions\Imports\Migrations;

use App\Enums\ImportMigrationStatus;
use App\Exceptions\InvariantViolationException;
use App\Models\ImportMigration;
use App\Models\ImportRun;
use Illuminate\Support\Facades\DB;

/**
 * Starts the import of a migration that has been checked. Its runs are
 * imported on the queue, one after another in their order, and the rows
 * with problems are left out.
 */
final class ConfirmImportMigrationAction
{
    public function __construct(
        private readonly AdvanceImportMigrationAction $advance,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(ImportMigration $migration): ImportMigration
    {
        $migration = DB::transaction(function () use ($migration): ImportMigration {
            $migration = ImportMigration::query()->whereKey($migration->getKey())->lockForUpdate()->firstOrFail();

            if ($migration->status !== ImportMigrationStatus::Ready) {
                throw new InvariantViolationException('This migration is not waiting to be started.');
            }

            if ($migration->runs->every(fn (ImportRun $run): bool => $run->importableCount() === 0)) {
                throw new InvariantViolationException('No row passed the check, so there is nothing to import.');
            }

            $migration->forceFill(['status' => ImportMigrationStatus::Importing, 'started_at' => now()])->save();

            return $migration;
        });

        return $this->advance->handle($migration);
    }
}
