<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\DateOnly;
use App\Enums\GiftEntryType;
use App\Enums\GiftStatus;
use App\Enums\LedgerStatus;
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
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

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
 * @property int|null $giving_page_id
 * @property bool $acknowledged_elsewhere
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
 * @property-read GivingPage|null $givingPage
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
    'giving_page_id',
    'acknowledged_elsewhere',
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
        'acknowledged_elsewhere' => false,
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
     * What has been reversed out of this gift so far, as a positive number
     * of cents. Read from `reversed_cents` when `withReversedCents()` loaded it.
     */
    public function reversedCents(): int
    {
        // A loaded total is null for a gift with no reversals, so the test
        // is whether it was loaded, not whether it has a value.
        $reversed = array_key_exists('reversed_cents', $this->attributes)
            ? $this->attributes['reversed_cents']
            : $this->reversals()->where('status', GiftStatus::Posted)->sum('amount_cents');

        return -(int) $reversed;
    }

    /**
     * What is left of the gift after its reversals.
     */
    public function standingCents(): int
    {
        return $this->amount_cents - $this->reversedCents();
    }

    public function ledgerStatus(): LedgerStatus
    {
        return match (true) {
            ! $this->isPosted() => LedgerStatus::Draft,
            $this->isReversal() => LedgerStatus::Reversal,
            $this->reversedCents() <= 0 => LedgerStatus::Posted,
            $this->standingCents() <= 0 => LedgerStatus::Reversed,
            default => LedgerStatus::PartlyReversed,
        };
    }

    /**
     * The receipt that acknowledges this gift, if one is in force.
     */
    public function receiptInForce(): ?Receipt
    {
        return $this->receipts->first(fn (Receipt $receipt): bool => $receipt->voided_at === null);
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
     * Posted gifts that still stand: not a reversal, and not reversed in full.
     *
     * Written as "no posted reversal of the gift, among reversals that
     * total its amount", so the database can join a whole ledger to its
     * few reversals at once, and still look up one gift's reversals by
     * index when it is asked about one donor's gifts. Only a gift with a
     * reversal has its reversals totaled.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function standing(Builder $query): void
    {
        $query
            ->where($this->qualifyColumn('status'), GiftStatus::Posted)
            ->where($this->qualifyColumn('entry_type'), GiftEntryType::Gift)
            ->whereNotExists(fn (QueryBuilder $reversal) => $reversal
                ->from('gifts as reversal')
                ->whereNotNull('reversal.reverses_gift_id')
                ->whereColumn('reversal.reverses_gift_id', 'gifts.id')
                ->where('reversal.status', GiftStatus::Posted)
                ->where(
                    fn (QueryBuilder $reversed) => $reversed
                        ->from('gifts as reversals')
                        ->whereColumn('reversals.reverses_gift_id', 'gifts.id')
                        ->where('reversals.status', GiftStatus::Posted)
                        ->selectRaw('-sum(reversals.amount_cents)'),
                    '>=',
                    DB::raw('gifts.amount_cents'),
                ));
    }

    /**
     * The same gifts as `standing()`, for a query that is already about one
     * donor's gifts, such as the date of a donor's latest gift.
     *
     * Each gift's reversals are totaled by a lookup of its own. Asked about
     * one donor, the database may otherwise walk every reversal on file to
     * compare them with a handful of gifts, and a list of donors then costs
     * that walk for each. Across a whole ledger `standing()` is the one to
     * use: there the single join is far cheaper than a lookup for each
     * gift.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function standingForOneDonor(Builder $query): void
    {
        // A gift with no posted reversal has no total, and stands.
        $query
            ->where($this->qualifyColumn('status'), GiftStatus::Posted)
            ->where($this->qualifyColumn('entry_type'), GiftEntryType::Gift)
            ->whereRaw(
                'coalesce((select -sum(reversals.amount_cents) from gifts as reversals'
                .' where reversals.reverses_gift_id = gifts.id and reversals.status = ?), gifts.amount_cents - 1) < gifts.amount_cents',
                [GiftStatus::Posted->value],
            );
    }

    /**
     * Load `reversed_cents`: the sum of the posted reversals of each gift,
     * which is zero or negative.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function withReversedCents(Builder $query): void
    {
        $query->withSum(
            ['reversals as reversed_cents' => fn (Builder $reversals) => $reversals->where('status', GiftStatus::Posted)],
            'amount_cents',
        );
    }

    /**
     * Standing gifts that no receipt in force acknowledges. A gift that was
     * acknowledged before it was imported is not among them.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function unacknowledged(Builder $query): void
    {
        $query->standing()
            ->where($this->qualifyColumn('acknowledged_elsewhere'), false)
            ->whereNotExists(self::receiptInForceFor(...));
    }

    /**
     * Standing gifts that a receipt in force acknowledges, or that were
     * acknowledged before they were imported.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function acknowledged(Builder $query): void
    {
        $query->standing()->where(fn (Builder $query) => $query
            ->where($this->qualifyColumn('acknowledged_elsewhere'), true)
            ->orWhereExists(self::receiptInForceFor(...)));
    }

    /**
     * A receipt that has not been voided lists the gift. Written as a
     * condition on each gift, not as a list of every receipted gift: a
     * list that large is compared row by row once it outgrows memory.
     */
    private static function receiptInForceFor(QueryBuilder $receipts): void
    {
        $receipts->from('gift_receipt')
            ->join('receipts', 'receipts.id', '=', 'gift_receipt.receipt_id')
            ->whereNull('receipts.voided_at')
            ->whereColumn('gift_receipt.gift_id', 'gifts.id');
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
     * The giving page the gift was made on, if it was made on one.
     *
     * @return BelongsTo<GivingPage, $this>
     */
    public function givingPage(): BelongsTo
    {
        return $this->belongsTo(GivingPage::class);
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
            'acknowledged_elsewhere' => 'boolean',
            'reversal_reason' => ReversalReason::class,
            'custom_fields' => 'array',
            'posted_at' => 'datetime',
        ];
    }
}
