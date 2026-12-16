<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ImportRowStatus;
use Database\Factories\ImportRunRowFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row of an imported file: its cells as they were uploaded, what the
 * check read them as, and the record the import made or matched.
 *
 * @property int $id
 * @property int $import_run_id
 * @property int $row_number The row's number in the file, where the header is row 1.
 * @property list<string> $cells
 * @property array<string, mixed>|null $parsed
 * @property ImportRowStatus $status
 * @property string|null $message
 * @property string|null $source_id The legacy identifier the check read from the row, as `sourceId()` keeps one.
 * @property int|null $constituent_id
 * @property int|null $gift_id
 * @property int|null $fund_id
 * @property int|null $campaign_id
 * @property int|null $interaction_id
 * @property-read ImportRun $run
 * @property-read Constituent|null $constituent
 * @property-read Gift|null $gift
 * @property-read Fund|null $fund
 * @property-read Campaign|null $campaign
 * @property-read Interaction|null $interaction
 */
#[Fillable(['import_run_id', 'row_number', 'cells', 'parsed', 'status', 'message', 'constituent_id', 'gift_id', 'fund_id', 'campaign_id', 'interaction_id'])]
class ImportRunRow extends Model
{
    /** @use HasFactory<ImportRunRowFactory> */
    use HasFactory;

    public $timestamps = false;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'pending',
    ];

    /**
     * The most characters of a legacy identifier that are kept as they
     * are. A longer one is kept as its hash.
     */
    private const int SOURCE_ID_LENGTH = 191;

    /**
     * A legacy identifier as a row keeps it, and as a row that names it is
     * looked for.
     */
    public static function sourceId(string $legacyId): string
    {
        return mb_strlen($legacyId) > self::SOURCE_ID_LENGTH ? 'sha256:'.hash('sha256', $legacyId) : $legacyId;
    }

    /**
     * @return BelongsTo<ImportRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(ImportRun::class, 'import_run_id');
    }

    /**
     * @return BelongsTo<Constituent, $this>
     */
    public function constituent(): BelongsTo
    {
        return $this->belongsTo(Constituent::class);
    }

    /**
     * @return BelongsTo<Gift, $this>
     */
    public function gift(): BelongsTo
    {
        return $this->belongsTo(Gift::class);
    }

    /**
     * @return BelongsTo<Fund, $this>
     */
    public function fund(): BelongsTo
    {
        return $this->belongsTo(Fund::class);
    }

    /**
     * @return BelongsTo<Campaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /**
     * @return BelongsTo<Interaction, $this>
     */
    public function interaction(): BelongsTo
    {
        return $this->belongsTo(Interaction::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cells' => 'array',
            'parsed' => 'array',
            'status' => ImportRowStatus::class,
        ];
    }
}
