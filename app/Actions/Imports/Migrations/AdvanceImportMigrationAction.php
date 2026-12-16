<?php

declare(strict_types=1);

namespace App\Actions\Imports\Migrations;

use App\Actions\Imports\CheckImportRunAction;
use App\Actions\Imports\ConfirmImportAction;
use App\Actions\Imports\StageImportRunAction;
use App\Enums\DuplicatePolicy;
use App\Enums\ImportMigrationStatus;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Exceptions\InvariantViolationException;
use App\Jobs\StageImportRun;
use App\Models\ImportMigration;
use App\Models\ImportRun;
use Illuminate\Support\Facades\DB;

/**
 * Moves a migration on when one of its runs has got as far as it can.
 *
 * While the migration is checked, its runs are read and checked one at a
 * time: the next is read when the one before it is ready, so that a later
 * run's check can see the rows before it. Once a person has started the
 * import, the runs are imported one at a time, in the same order.
 *
 * It decides from where the runs stand and writes under a lock on the
 * migration, so it is safe to ask again: a run is started once, and a
 * reading that is under way is not begun a second time.
 */
final class AdvanceImportMigrationAction
{
    public function __construct(
        private readonly ConfirmImportAction $confirm,
        private readonly StageImportRunAction $stage,
        private readonly CheckImportRunAction $check,
    ) {}

    /**
     * What a migration does with a row that looks like a record on file.
     * It creates every constituent and gift its source holds, and takes
     * only a legacy identifier as proof that a row is already on file. A
     * fund or a campaign on file is used as it is.
     */
    public static function policyFor(ImportType $type): DuplicatePolicy
    {
        return in_array(DuplicatePolicy::CreateNew, DuplicatePolicy::for($type), true)
            ? DuplicatePolicy::CreateNew
            : DuplicatePolicy::Skip;
    }

    /**
     * Move on the migration a run belongs to, if it belongs to one.
     */
    public function forRun(ImportRun $run): void
    {
        $migration = ImportMigration::query()->find($run->import_migration_id);

        if ($migration !== null) {
            $this->handle($migration);
        }
    }

    public function handle(ImportMigration $migration): ImportMigration
    {
        [$migration, $toRead] = DB::transaction(function () use ($migration): array {
            $migration = ImportMigration::query()->whereKey($migration->getKey())->lockForUpdate()->firstOrFail();
            $current = $migration->currentRun();

            if ($migration->status === ImportMigrationStatus::Checking) {
                if ($current === null) {
                    $migration->forceFill(['status' => ImportMigrationStatus::Ready])->save();
                }

                return [$migration, $current !== null && $this->isWaitingToBeRead($current) ? $current : null];
            }

            if ($migration->status !== ImportMigrationStatus::Importing) {
                return [$migration, null];
            }

            match ($current?->status) {
                null => $migration->forceFill(['status' => ImportMigrationStatus::Finished, 'finished_at' => now()])->save(),
                ImportRunStatus::Ready => $this->confirm->handle($current, self::policyFor($current->type), forMigration: true),
                ImportRunStatus::Failed => $migration->forceFill([
                    'status' => ImportMigrationStatus::Failed,
                    'failure_reason' => $current->failure_reason,
                    'finished_at' => now(),
                ])->save(),
                default => null,
            };

            return [$migration, null];
        });

        if ($toRead !== null) {
            StageImportRun::dispatch($toRead)->afterCommit();
        }

        return $migration;
    }

    /**
     * Carry on a migration that stopped: the reading or the check of the
     * run it had reached, or that run's import.
     *
     * @throws InvariantViolationException
     */
    public function resume(ImportMigration $migration): ImportMigration
    {
        return DB::transaction(function () use ($migration): ImportMigration {
            $migration = ImportMigration::query()->whereKey($migration->getKey())->lockForUpdate()->firstOrFail();
            $current = $migration->currentRun();

            if ($current === null || ! $migration->hasStopped()) {
                throw new InvariantViolationException('This migration has not stopped.');
            }

            if ($migration->status === ImportMigrationStatus::Checking) {
                $current->status === ImportRunStatus::Staging
                    ? $this->stage->resume($current)
                    : $this->check->resume($current);

                return $migration;
            }

            $this->confirm->resume($current, forMigration: true);

            $migration->forceFill(['status' => ImportMigrationStatus::Importing, 'failure_reason' => null, 'finished_at' => null])->save();

            return $migration;
        });
    }

    /**
     * Whether a run's turn has come and nothing has been read for it yet.
     */
    private function isWaitingToBeRead(ImportRun $run): bool
    {
        return $run->status === ImportRunStatus::Staging
            && ! $run->hasStopped()
            && $run->source_cursor === null
            && $run->row_count === 0;
    }
}
