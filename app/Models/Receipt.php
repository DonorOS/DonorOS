<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\DateOnly;
use App\Enums\DeliveryMethod;
use App\Enums\ReceiptType;
use Carbon\CarbonImmutable;
use Database\Factories\ReceiptFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * A numbered record of what was sent to a donor. It stores the document as
 * sent, so a reprint serves `body_html` and is never rendered from live data.
 * A receipt is not edited: it is voided, and a correction is a new receipt.
 *
 * @property int $id
 * @property int $receipt_number
 * @property ReceiptType $type
 * @property int|null $constituent_id
 * @property int|null $household_id
 * @property DeliveryMethod $delivery_method
 * @property CarbonImmutable|null $period_start
 * @property CarbonImmutable|null $period_end
 * @property string $currency
 * @property int $total_amount_cents
 * @property int $total_tax_deductible_cents
 * @property string $recipient_name
 * @property array<string, mixed> $snapshot
 * @property string $body_html
 * @property Carbon $issued_at
 * @property int|null $issued_by
 * @property Carbon|null $voided_at
 * @property string|null $void_reason
 * @property int|null $replaces_receipt_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Constituent|null $constituent
 * @property-read Household|null $household
 * @property-read Receipt|null $replaces
 * @property-read Collection<int, Gift> $gifts
 */
#[Fillable([
    'receipt_number',
    'type',
    'constituent_id',
    'household_id',
    'delivery_method',
    'period_start',
    'period_end',
    'currency',
    'total_amount_cents',
    'total_tax_deductible_cents',
    'recipient_name',
    'snapshot',
    'body_html',
    'issued_at',
    'issued_by',
    'replaces_receipt_id',
])]
class Receipt extends Model
{
    /** @use HasFactory<ReceiptFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = [
        'currency' => 'USD',
    ];

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }

    /**
     * @return BelongsTo<Constituent, $this>
     */
    public function constituent(): BelongsTo
    {
        return $this->belongsTo(Constituent::class);
    }

    /**
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /**
     * The receipt this one corrects.
     *
     * @return BelongsTo<Receipt, $this>
     */
    public function replaces(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_receipt_id');
    }

    /**
     * @return BelongsToMany<Gift, $this>
     */
    public function gifts(): BelongsToMany
    {
        return $this->belongsToMany(Gift::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'receipt_number' => 'integer',
            'type' => ReceiptType::class,
            'delivery_method' => DeliveryMethod::class,
            'period_start' => DateOnly::class,
            'period_end' => DateOnly::class,
            'total_amount_cents' => 'integer',
            'total_tax_deductible_cents' => 'integer',
            'snapshot' => 'array',
            'issued_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }
}
