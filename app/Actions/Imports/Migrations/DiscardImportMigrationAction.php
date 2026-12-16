<?php

declare(strict_types=1);

namespace App\Actions\Imports\Migrations;

use App\Actions\Imports\DiscardImportAction;
use App\Enums\ImportMigrationStatus;
use App\Exceptions\InvariantViolationException;
use App\Models\ImportMigration;
use Illuminate\Support\Facades\DB;

/**
 * Discards a migration nothing has been imported from: its staged rows are
 * removed, and it stays in the history with its runs. A job still reading
 * or checking one of the runs finds it discarded and stops.
 */
final class DiscardImportMigrationAction
{
    public function __construct(
        private readonly DiscardImportAction $discard,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(ImportMigration $migration): ImportMigration
    {
        return DB::transaction(function () use ($migration): ImportMigration {
            $migration = ImportMigration::query()->whereKey($migration->getKey())->lockForUpdate()->firstOrFail();

            if (! $migration->canBeDiscarded()) {
                throw new InvariantViolationException(
                    $migration->status === ImportMigrationStatus::Canceled
                        ? 'This migration was already discarded.'
                        : 'This migration has already started, so it cannot be discarded.',
                );
            }

            foreach ($migration->runs as $run) {
                $this->discard->handle($run, forMigration: true);
            }

            $migration->forceFill(['status' => ImportMigrationStatus::Canceled, 'finished_at' => now()])->save();

            return $migration;
        });
    }
}
