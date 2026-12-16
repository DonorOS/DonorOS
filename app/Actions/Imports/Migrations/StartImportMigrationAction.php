<?php

declare(strict_types=1);

namespace App\Actions\Imports\Migrations;

use App\Actions\Imports\StartSourceImportAction;
use App\Enums\ImportMigrationStatus;
use App\Enums\ImportType;
use App\Exceptions\InvariantViolationException;
use App\Models\ImportMigration;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Starts a migration: the records of another system, brought over a kind
 * at a time. A run is recorded for each kind a person chose, in the order
 * they are imported, and the reading of the first is queued. Nothing is
 * written to a record until a person has seen the whole dry run and said
 * so.
 */
final class StartImportMigrationAction
{
    private const string UNDER_WAY = 'A migration from this source is already under way. Finish it or discard it before starting another.';

    public function __construct(
        private readonly StartSourceImportAction $runs,
        private readonly AdvanceImportMigrationAction $advance,
    ) {}

    /**
     * @param  list<ImportType>  $types  The kinds of record to bring over.
     * @param  bool  $markAcknowledged  Whether a gift that does not say is taken as acknowledged before it was imported.
     *
     * @throws InvariantViolationException
     */
    public function handle(string $source, array $types, bool $markAcknowledged = true, ?User $startedBy = null): ImportMigration
    {
        $migration = DB::transaction(function () use ($source, $types, $markAcknowledged, $startedBy): ImportMigration {
            // The kinds are read and imported in one order, whatever order they were chosen in.
            $types = array_values(array_filter(ImportType::cases(), fn (ImportType $type): bool => in_array($type, $types, true)));

            if ($types === []) {
                throw new InvariantViolationException('Choose at least one kind of record to bring over.');
            }

            $isUnderWay = ImportMigration::query()
                ->where('source', $source)
                ->whereNotIn('status', [ImportMigrationStatus::Finished, ImportMigrationStatus::Canceled])
                ->exists();

            if ($isUnderWay) {
                throw new InvariantViolationException(self::UNDER_WAY);
            }

            try {
                $migration = ImportMigration::create([
                    'source' => $source,
                    'options' => [
                        'types' => array_map(fn (ImportType $type): string => $type->value, $types),
                        'mark_acknowledged' => $markAcknowledged,
                    ],
                    'created_by' => $startedBy?->id,
                ]);
            } catch (UniqueConstraintViolationException) {
                // Someone else started one in the same moment, and the database kept it to one.
                throw new InvariantViolationException(self::UNDER_WAY);
            }

            foreach ($types as $index => $type) {
                $this->runs
                    ->record($source, $type, $startedBy, $type === ImportType::Gifts ? ['mark_acknowledged' => $markAcknowledged] : [])
                    ->forceFill(['import_migration_id' => $migration->id, 'position' => $index + 1])
                    ->save();
            }

            return $migration;
        });

        return $this->advance->handle($migration);
    }
}
