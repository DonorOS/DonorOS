<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DuplicatePolicy;
use App\Enums\ImportDateOrder;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use Database\Factories\ImportRunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One CSV file, or the records of one kind read from a source, on the way
 * into the records: the columns it has, the fields they were matched to,
 * what the check found, and what the import did.
 *
 * @property int $id
 * @property ImportType $type
 * @property ImportRunStatus $status
 * @property string $source How the rows arrived: `csv` for an uploaded file, or the key of a source.
 * @property string $reference_source The name the rows' legacy identifiers are kept under.
 * @property string $original_filename
 * @property list<string> $headers
 * @property array<int, string> $mapping The field each matched column holds, by the column's position.
 * @property array<string, mixed> $options
 * @property DuplicatePolicy $duplicate_policy
 * @property array<string, mixed>|null $source_cursor Where the source said to carry on reading from.
 * @property Carbon|null $staged_at
 * @property int|null $import_migration_id The migration the run is part of, if it is part of one.
 * @property int|null $position Its place among the migration's runs, from 1.
 * @property int $row_count
 * @property int $row_cursor The number of the last row the check, and then the import, has passed.
 * @property int $new_count
 * @property int $match_count
 * @property int $issue_count
 * @property int $processed_count
 * @property int $created_count
 * @property int $updated_count
 * @property int $skipped_count
 * @property int $failed_count
 * @property string|null $failure_reason
 * @property int|null $created_by
 * @property Carbon|null $checked_at
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $rows_cleared_at When what the run read was cleared from its rows, `ROWS_KEPT_DAYS` days after it finished.
 * @property int|null $more_contact_details_count How many of its constituents had more contact details than were imported, saved when its rows are cleared.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $createdBy
 * @property-read ImportMigration|null $migration
 * @property-read Collection<int, ImportRunRow> $rows
 */
#[Fillable(['type', 'source', 'reference_source', 'original_filename', 'headers', 'mapping', 'options', 'created_by'])]
class ImportRun extends Model
{
    /** @use HasFactory<ImportRunFactory> */
    use HasFactory;

    /**
     * How a run from an uploaded file is recorded in `source`. No source
     * can be registered under it.
     */
    public const string CSV = 'csv';

    /**
     * How long a finished run keeps what it read, in days: long enough to
     * check the import against the old system and to fix the rows that
     * were left out.
     */
    public const int ROWS_KEPT_DAYS = 90;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'mapping',
        'source' => self::CSV,
        'reference_source' => 'legacy_import',
        'mapping' => '{}',
        'options' => '{}',
        'duplicate_policy' => 'skip',
        'row_count' => 0,
        'row_cursor' => 0,
        'new_count' => 0,
        'match_count' => 0,
        'issue_count' => 0,
        'processed_count' => 0,
        'created_count' => 0,
        'updated_count' => 0,
        'skipped_count' => 0,
        'failed_count' => 0,
    ];

    /**
     * @return HasMany<ImportRunRow, $this>
     */
    public function rows(): HasMany
    {
        return $this->hasMany(ImportRunRow::class);
    }

    /**
     * The rows the check or the import has yet to pass, in order. They are
     * read from where the run stands, so a slice costs the same wherever
     * in the run it is.
     *
     * @return HasMany<ImportRunRow, $this>
     */
    public function rowsAhead(): HasMany
    {
        return $this->rows()->where('row_number', '>', $this->row_cursor)->orderBy('row_number');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<ImportMigration, $this>
     */
    public function migration(): BelongsTo
    {
        return $this->belongsTo(ImportMigration::class, 'import_migration_id');
    }

    /**
     * Whether the run is one of a migration's. Such a run is started,
     * carried on, and discarded with its migration, and never alone.
     */
    public function belongsToMigration(): bool
    {
        return $this->import_migration_id !== null;
    }

    /**
     * The position of the column each field was matched to, by field.
     *
     * @return array<string, int>
     */
    public function columns(): array
    {
        return array_flip($this->mapping);
    }

    /**
     * Whether the rows were read from a source, and not uploaded as a file.
     */
    public function isFromSource(): bool
    {
        return $this->source !== self::CSV;
    }

    /**
     * Whether the reading of a source, or the check of what was read, has
     * stopped and waits to be carried on.
     */
    public function hasStopped(): bool
    {
        return $this->failure_reason !== null
            && ($this->status === ImportRunStatus::Staging || $this->status === ImportRunStatus::Checking);
    }

    /**
     * Whether what the run read has been cleared from its rows. Each row
     * keeps its outcome and the record it became.
     */
    public function rowsAreCleared(): bool
    {
        return $this->rows_cleared_at !== null;
    }

    /**
     * The day what a finished run read is cleared from its rows, or null
     * for a run that has not finished or holds nothing more to clear.
     */
    public function rowsKeptUntil(): ?Carbon
    {
        if ($this->status !== ImportRunStatus::Finished || $this->finished_at === null || $this->rowsAreCleared()) {
            return null;
        }

        return $this->finished_at->copy()->addDays(self::ROWS_KEPT_DAYS);
    }

    /**
     * Whether the run can still be discarded: nothing of it has been
     * imported, and the queue is not in the middle of its check. A run of
     * a migration is discarded with the migration.
     */
    public function canBeDiscarded(): bool
    {
        return ! $this->belongsToMigration()
            && ($this->status === ImportRunStatus::Staging || $this->status->isWaiting() || $this->hasStopped());
    }

    /**
     * How many records the source read and left out, by what they are, in
     * the order of their names. PostgreSQL keeps the keys of a JSON object
     * in an order of its own, so the order they were counted in is not kept.
     *
     * @return array<string, int>
     */
    public function leftOut(): array
    {
        $counts = [];

        foreach ((array) ($this->options['left_out'] ?? []) as $what => $count) {
            if (is_int($count) && $count > 0) {
                $counts[(string) $what] = $count;
            }
        }

        ksort($counts, SORT_STRING | SORT_FLAG_CASE);

        return $counts;
    }

    /**
     * How many records the source said it holds, when it has said.
     */
    public function sourceTotal(): ?int
    {
        $total = $this->options['source_total'] ?? null;

        return is_int($total) ? $total : null;
    }

    public function dateOrder(): ImportDateOrder
    {
        return ImportDateOrder::tryFrom((string) ($this->options['date_order'] ?? '')) ?? ImportDateOrder::MonthFirst;
    }

    /**
     * How many rows the import will take up: the new ones, and the ones
     * already on file, which the duplicate choice decides.
     */
    public function importableCount(): int
    {
        return $this->new_count + $this->match_count;
    }

    /**
     * How many rows were set aside with a reason, at the check or since.
     */
    public function errorCount(): int
    {
        return $this->issue_count + $this->failed_count;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ImportType::class,
            'status' => ImportRunStatus::class,
            'headers' => 'array',
            'mapping' => 'array',
            'options' => 'array',
            'duplicate_policy' => DuplicatePolicy::class,
            'source_cursor' => 'array',
            'staged_at' => 'datetime',
            'checked_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'rows_cleared_at' => 'datetime',
        ];
    }
}
