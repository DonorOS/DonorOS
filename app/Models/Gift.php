<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\DateOnly;
use App\Enums\GiftEntryType;
use App\Enums\GiftStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReversalReason;
use Carbon\CarbonImmutable;
use Database\Factories\GiftFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Carbon;

/**
 * A ledger entry: a gift, or a reversal with negative amounts.
 *
 * An entry is a draft until it is posted. A posted entry is never edited or
 * deleted. The posting state is not mass assignable: only the ledger actions
 * in `App\Actions\Gifts` write it.
 *
 * @property int $id
 * @property GiftEntryType $entry_type
 * @property GiftStatus $status
 * @property int $donor_id
 * @property CarbonImmutable $gift_date
 * @property int $amount_cents
 * @property string $currency
 * @property int $fair_market_value_cents
 * @property int $tax_deductible_cents
 * @property PaymentMethod $payment_method
 * @property string|null $check_number
 * @property CarbonImmutable|null $check_date
 * @property string|null $processor
 * @property string|null $processor_payment_id
 * @property string|null $asset_description
 * @property string|null $memo
 * @property bool $is_anonymous
 * @property int|null $batch_id
 * @property int|null $pledge_id
 * @property int|null $recurring_plan_id
 * @property int|null $reverses_gift_id
 * @property ReversalReason|null $reversal_reason
 * @property int|null $replaces_gift_id
 * @property array<string, mixed> $custom_fields
 * @property int|null $created_by
 * @property int|null $posted_by
 * @property Carbon|null $posted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Constituent $donor
 * @property-read Collection<int, GiftDesignation> $designations
 * @property-read Collection<int, SoftCredit> $softCredits
 * @property-read Collection<int, Interaction> $interactions
 * @property-read GiftTribute|null $tribute
 * @property-read GiftBatch|null $batch
 * @property-read Pledge|null $pledge
 * @property-read RecurringPlan|null $recurringPlan
 * @property-read Gift|null $reverses
 * @property-read Gift|null $replaces
 * @property-read Collection<int, Gift> $reversals
 * @property-read Gift|null $replacement
 * @property-read Collection<int, Receipt> $receipts
 * @property-read Collection<int, Tag> $tags
 * @property-read Collection<int, ExternalReference> $externalReferences
 */
#[Fillable([
    'entry_type',
    'donor_id',
    'gift_date',
    'amount_cents',
    'currency',
    'fair_market_value_cents',
    'tax_deductible_cents',
    'payment_method',
    'check_number',
    'check_date',
    'processor',
    'processor_payment_id',
    'asset_description',
    'memo',
    'is_anonymous',
    'batch_id',
    'pledge_id',
    'recurring_plan_id',
    'reverses_gift_id',
    'reversal_reason',
    'replaces_gift_id',
    'custom_fields',
    'created_by',
])]
class Gift extends Model
{
    /** @use HasFactory<GiftFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = [
        'entry_type' => 'gift',
        'status' => 'draft',
        'currency' => 'USD',
        'fair_market_value_cents' => 0,
        'is_anonymous' => false,
        'custom_fields' => '{}',
    ];

    public function isPosted(): bool
    {
        return $this->status === GiftStatus::Posted;
    }

    public function isReversal(): bool
    {
        return $this->entry_type === GiftEntryType::Reversal;
    }

    /**
     * Entries that are part of the ledger. Every report reads these and no others.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function posted(Builder $query): void
    {
        $query->where($this->qualifyColumn('status'), GiftStatus::Posted);
    }

    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function draft(Builder $query): void
    {
        $query->where($this->qualifyColumn('status'), GiftStatus::Draft);
    }

    /**
     * The legal donor, who holds the hard credit.
     *
     * @return BelongsTo<Constituent, $this>
     */
    public function donor(): BelongsTo
    {
        return $this->belongsTo(Constituent::class, 'donor_id');
    }

    /**
     * @return HasMany<GiftDesignation, $this>
     */
    public function designations(): HasMany
    {
        return $this->hasMany(GiftDesignation::class);
    }

    /**
     * @return HasMany<SoftCredit, $this>
     */
    public function softCredits(): HasMany
    {
        return $this->hasMany(SoftCredit::class);
    }

    /**
     * @return HasMany<Interaction, $this>
     */
    public function interactions(): HasMany
    {
        return $this->hasMany(Interaction::class);
    }

    /**
     * @return HasOne<GiftTribute, $this>
     */
    public function tribute(): HasOne
    {
        return $this->hasOne(GiftTribute::class);
    }

    /**
     * @return BelongsTo<GiftBatch, $this>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(GiftBatch::class, 'batch_id');
    }

    /**
     * @return BelongsTo<Pledge, $this>
     */
    public function pledge(): BelongsTo
    {
        return $this->belongsTo(Pledge::class);
    }

    /**
     * @return BelongsTo<RecurringPlan, $this>
     */
    public function recurringPlan(): BelongsTo
    {
        return $this->belongsTo(RecurringPlan::class);
    }

    /**
     * The entry this reversal reverses.
     *
     * @return BelongsTo<Gift, $this>
     */
    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_gift_id');
    }

    /**
     * The entry this corrected re-entry replaces.
     *
     * @return BelongsTo<Gift, $this>
     */
    public function replaces(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_gift_id');
    }

    /**
     * @return HasMany<Gift, $this>
     */
    public function reversals(): HasMany
    {
        return $this->hasMany(self::class, 'reverses_gift_id');
    }

    /**
     * @return HasOne<Gift, $this>
     */
    public function replacement(): HasOne
    {
        return $this->hasOne(self::class, 'replaces_gift_id');
    }

    /**
     * @return BelongsToMany<Receipt, $this>
     */
    public function receipts(): BelongsToMany
    {
        return $this->belongsToMany(Receipt::class);
    }

    /**
     * @return MorphToMany<Tag, $this>
     */
    public function tags(): MorphToMany
    {
        return $this->morphToMany(Tag::class, 'taggable');
    }

    /**
     * @return MorphMany<ExternalReference, $this>
     */
    public function externalReferences(): MorphMany
    {
        return $this->morphMany(ExternalReference::class, 'referenceable');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'entry_type' => GiftEntryType::class,
            'status' => GiftStatus::class,
            'gift_date' => DateOnly::class,
            'amount_cents' => 'integer',
            'fair_market_value_cents' => 'integer',
            'tax_deductible_cents' => 'integer',
            'payment_method' => PaymentMethod::class,
            'check_date' => DateOnly::class,
            'is_anonymous' => 'boolean',
            'reversal_reason' => ReversalReason::class,
            'custom_fields' => 'array',
            'posted_at' => 'datetime',
        ];
    }
}
