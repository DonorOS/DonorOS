<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ImportMigrationStatus;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use Database\Factories\ImportMigrationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The records of another system, brought over in one piece: a run for each
 * kind of record a person chose, read from one source and imported in
 * order, after one dry run across them all.
 *
 * @property int $id
 * @property string $source The key of the source the records come from.
 * @property ImportMigrationStatus $status
 * @property array<string, mixed> $options
 * @property string|null $failure_reason
 * @property int|null $created_by
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $createdBy
 * @property-read Collection<int, ImportRun> $runs
 */
#[Fillable(['source', 'options', 'created_by'])]
class ImportMigration extends Model
{
    /** @use HasFactory<ImportMigrationFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'checking',
        'options' => '{}',
    ];

    /**
     * The migration's runs, in the order they are read and imported.
     *
     * @return HasMany<ImportRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(ImportRun::class)->orderBy('position');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The kinds of record a person chose to bring over.
     *
     * @return list<ImportType>
     */
    public function types(): array
    {
        $types = [];

        foreach ((array) ($this->options['types'] ?? []) as $type) {
            $type = ImportType::tryFrom((string) $type);

            if ($type !== null) {
                $types[] = $type;
            }
        }

        return $types;
    }

    /**
     * Whether its gifts come in as acknowledged before they were imported,
     * where a gift does not say.
     */
    public function marksAcknowledged(): bool
    {
        return (bool) ($this->options['mark_acknowledged'] ?? true);
    }

    /**
     * The run the migration has reached: the first that is not yet
     * checked, and once the import has begun, the first that has not
     * finished. Null when none is left.
     */
    public function currentRun(): ?ImportRun
    {
        $passed = $this->status === ImportMigrationStatus::Checking ? ImportRunStatus::Ready : ImportRunStatus::Finished;

        return $this->runs->first(fn (ImportRun $run): bool => $run->status !== $passed);
    }

    /**
     * Whether the migration is waiting for a person to carry it on: the
     * reading or the check of a run stopped, or its import did.
     */
    public function hasStopped(): bool
    {
        return $this->status === ImportMigrationStatus::Failed
            || ($this->status === ImportMigrationStatus::Checking && $this->currentRun()?->hasStopped() === true);
    }

    /**
     * Why the migration stopped, in words safe to show.
     */
    public function stoppedReason(): ?string
    {
        if (! $this->hasStopped()) {
            return null;
        }

        return $this->failure_reason ?? $this->currentRun()->failure_reason ?? 'The migration stopped before it finished.';
    }

    /**
     * Whether it can still be discarded: nothing of it has been imported.
     */
    public function canBeDiscarded(): bool
    {
        return $this->status === ImportMigrationStatus::Checking || $this->status === ImportMigrationStatus::Ready;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ImportMigrationStatus::class,
            'options' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
