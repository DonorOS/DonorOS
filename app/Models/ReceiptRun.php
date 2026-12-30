<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ReceiptRunStatus;
use App\Enums\ReceiptRunType;
use Database\Factories\ReceiptRunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One bulk run of receipts or year-end statements, worked through on the
 * queue. It keeps the counts of what was issued, emailed, set aside for
 * printing, and held back, and the reason for each one held back.
 *
 * @property int $id
 * @property ReceiptRunType $type
 * @property int|null $gift_batch_id
 * @property int|null $tax_year
 * @property ReceiptRunStatus $status
 * @property int $recipient_count
 * @property int $issued_count
 * @property int $emailed_count
 * @property int $print_count
 * @property int $held_count
 * @property int $failed_count
 * @property list<array{name: string, reason: string}> $exceptions
 * @property array{after: array{0: string, 1: int}|null}|null $listing_cursor Where the listing of recipients stands: null before it begins and once it is complete.
 * @property int|null $created_by
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read GiftBatch|null $batch
 * @property-read User|null $createdBy
 * @property-read Collection<int, Receipt> $receipts
 * @property-read Collection<int, ReceiptRunRecipient> $recipients
 */
#[Fillable(['type', 'gift_batch_id', 'tax_year', 'created_by'])]
class ReceiptRun extends Model
{
    /** @use HasFactory<ReceiptRunFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'queued',
        'exceptions' => '[]',
    ];

    /**
     * Whether the run is still listing whom it will write to, before it
     * issues anything.
     */
    public function isListing(): bool
    {
        return $this->status === ReceiptRunStatus::Running && $this->listing_cursor !== null;
    }

    /**
     * What the run covers, in words.
     */
    public function subject(): string
    {
        return match ($this->type) {
            ReceiptRunType::Batch => 'Receipts for '.($this->batch->name ?? "batch {$this->gift_batch_id}"),
            ReceiptRunType::Unacknowledged => 'Receipts for unacknowledged gifts',
            ReceiptRunType::AnnualStatements => "{$this->tax_year} giving statements",
        };
    }

    /**
     * @return BelongsTo<GiftBatch, $this>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(GiftBatch::class, 'gift_batch_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<Receipt, $this>
     */
    public function receipts(): HasMany
    {
        return $this->hasMany(Receipt::class);
    }

    /**
     * Everyone the run set out to reach, in the order it takes them.
     *
     * @return HasMany<ReceiptRunRecipient, $this>
     */
    public function recipients(): HasMany
    {
        return $this->hasMany(ReceiptRunRecipient::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ReceiptRunType::class,
            'status' => ReceiptRunStatus::class,
            'tax_year' => 'integer',
            'recipient_count' => 'integer',
            'issued_count' => 'integer',
            'emailed_count' => 'integer',
            'print_count' => 'integer',
            'held_count' => 'integer',
            'failed_count' => 'integer',
            'exceptions' => 'array',
            'listing_cursor' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
