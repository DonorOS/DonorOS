<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ReceiptChannel;
use App\Enums\ReceiptRunRecipientStatus;
use Database\Factories\ReceiptRunRecipientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One receipt a bulk run set out to issue: a gift's receipt, or the
 * statement of a constituent or a household. The row keeps how it could be
 * sent and what became of it.
 *
 * @property int $id
 * @property int $receipt_run_id
 * @property int $position
 * @property string $name
 * @property int|null $gift_id
 * @property int|null $constituent_id
 * @property int|null $household_id
 * @property ReceiptChannel $channel
 * @property ReceiptRunRecipientStatus $status
 * @property string|null $reason Why the recipient was held back, refused, or passed over.
 * @property int|null $receipt_id
 * @property-read ReceiptRun $run
 * @property-read Receipt|null $receipt
 */
#[Fillable(['receipt_run_id', 'position', 'name', 'gift_id', 'constituent_id', 'household_id', 'channel', 'status', 'reason'])]
class ReceiptRunRecipient extends Model
{
    /** @use HasFactory<ReceiptRunRecipientFactory> */
    use HasFactory;

    public $timestamps = false;

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'pending',
    ];

    /**
     * @return BelongsTo<ReceiptRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(ReceiptRun::class, 'receipt_run_id');
    }

    /**
     * @return BelongsTo<Receipt, $this>
     */
    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Receipt::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'channel' => ReceiptChannel::class,
            'status' => ReceiptRunRecipientStatus::class,
        ];
    }
}
