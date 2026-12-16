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
 * One CSV file on its way into the records: the columns it has, the fields
 * they were matched to, what the check found, and what the import did.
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
 * @property int $row_count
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
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $createdBy
 * @property-read Collection<int, ImportRunRow> $rows
 */
#[Fillable(['type', 'source', 'reference_source', 'original_filename', 'headers', 'mapping', 'options', 'created_by'])]
class ImportRun extends Model
{
    /** @use HasFactory<ImportRunFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'mapping',
        'source' => 'csv',
        'reference_source' => 'legacy_import',
        'mapping' => '{}',
        'options' => '{}',
        'duplicate_policy' => 'skip',
        'row_count' => 0,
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
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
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
            'checked_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
