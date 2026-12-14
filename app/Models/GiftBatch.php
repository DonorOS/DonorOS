<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\DateOnly;
use App\Enums\GiftBatchStatus;
use App\Enums\PaymentMethod;
use Carbon\CarbonImmutable;
use Database\Factories\GiftBatchFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Gifts keyed together and checked against a tally before they are posted.
 * The status is not mass assignable: the batch actions write it.
 *
 * @property int $id
 * @property string|null $name
 * @property string $currency
 * @property int|null $expected_count
 * @property int|null $expected_total_cents
 * @property GiftBatchStatus $status
 * @property Carbon|null $closed_at
 * @property int|null $closed_by
 * @property Carbon|null $posted_at
 * @property int|null $posted_by
 * @property int|null $created_by
 * @property string|null $created_via The AI connection that opened it, when one did (RFC 003).
 * @property CarbonImmutable|null $deposit_date
 * @property PaymentMethod $default_payment_method
 * @property int|null $default_fund_id
 * @property int|null $default_campaign_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Gift> $gifts
 * @property-read Fund|null $defaultFund
 * @property-read Campaign|null $defaultCampaign
 * @property-read User|null $postedBy
 */
#[Fillable([
    'name',
    'currency',
    'expected_count',
    'expected_total_cents',
    'created_by',
    'created_via',
    'deposit_date',
    'default_payment_method',
    'default_fund_id',
    'default_campaign_id',
])]
class GiftBatch extends Model
{
    /** @use HasFactory<GiftBatchFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = [
        'currency' => 'USD',
        'status' => 'open',
        'default_payment_method' => 'check',
    ];

    public function isOpen(): bool
    {
        return $this->status === GiftBatchStatus::Open;
    }

    public function isPosted(): bool
    {
        return $this->status === GiftBatchStatus::Posted;
    }

    /**
     * @return HasMany<Gift, $this>
     */
    public function gifts(): HasMany
    {
        return $this->hasMany(Gift::class, 'batch_id');
    }

    /**
     * The fund a new row in the batch starts with.
     *
     * @return BelongsTo<Fund, $this>
     */
    public function defaultFund(): BelongsTo
    {
        return $this->belongsTo(Fund::class, 'default_fund_id');
    }

    /**
     * @return BelongsTo<Campaign, $this>
     */
    public function defaultCampaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class, 'default_campaign_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function postedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'deposit_date' => DateOnly::class,
            'default_payment_method' => PaymentMethod::class,
            'expected_count' => 'integer',
            'expected_total_cents' => 'integer',
            'status' => GiftBatchStatus::class,
            'closed_at' => 'datetime',
            'posted_at' => 'datetime',
        ];
    }
}
