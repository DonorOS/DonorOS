<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\DateOnly;
use App\Enums\PaymentMethod;
use App\Enums\RecurringFrequency;
use App\Enums\RecurringPlanStatus;
use Carbon\CarbonImmutable;
use Database\Factories\RecurringPlanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An open-ended giving schedule, usually a gateway subscription. Each
 * successful charge becomes a posted gift that names the plan.
 *
 * @property int $id
 * @property int $constituent_id
 * @property int|null $fund_id
 * @property int|null $campaign_id
 * @property int|null $pledge_id
 * @property int|null $giving_page_id
 * @property int $amount_cents
 * @property string $currency
 * @property RecurringFrequency $frequency
 * @property RecurringPlanStatus $status
 * @property PaymentMethod $payment_method
 * @property CarbonImmutable|null $payment_method_expires_on
 * @property string|null $processor
 * @property string|null $processor_subscription_id
 * @property CarbonImmutable $started_on
 * @property CarbonImmutable|null $next_charge_on
 * @property int $failure_count
 * @property Carbon|null $last_failed_at
 * @property string|null $last_failure_reason
 * @property Carbon|null $canceled_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Constituent $constituent
 * @property-read GivingPage|null $givingPage
 * @property-read Fund|null $fund
 * @property-read Campaign|null $campaign
 * @property-read Pledge|null $pledge
 * @property-read Collection<int, Gift> $gifts
 */
#[Fillable([
    'constituent_id',
    'fund_id',
    'campaign_id',
    'pledge_id',
    'giving_page_id',
    'amount_cents',
    'currency',
    'frequency',
    'status',
    'payment_method',
    'payment_method_expires_on',
    'processor',
    'processor_subscription_id',
    'started_on',
    'next_charge_on',
    'failure_count',
    'last_failed_at',
    'last_failure_reason',
    'canceled_at',
])]
class RecurringPlan extends Model
{
    /** @use HasFactory<RecurringPlanFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = [
        'currency' => 'USD',
        'status' => 'active',
        'failure_count' => 0,
    ];

    /**
     * @return BelongsTo<Constituent, $this>
     */
    public function constituent(): BelongsTo
    {
        return $this->belongsTo(Constituent::class);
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
     * The pledge this plan fulfils, if any.
     *
     * @return BelongsTo<Pledge, $this>
     */
    public function pledge(): BelongsTo
    {
        return $this->belongsTo(Pledge::class);
    }

    /**
     * @return HasMany<Gift, $this>
     */
    public function gifts(): HasMany
    {
        return $this->hasMany(Gift::class);
    }

    /**
     * The giving page the plan was started on, if it was started on one.
     *
     * @return BelongsTo<GivingPage, $this>
     */
    public function givingPage(): BelongsTo
    {
        return $this->belongsTo(GivingPage::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'frequency' => RecurringFrequency::class,
            'status' => RecurringPlanStatus::class,
            'payment_method' => PaymentMethod::class,
            'payment_method_expires_on' => DateOnly::class,
            'started_on' => DateOnly::class,
            'next_charge_on' => DateOnly::class,
            'failure_count' => 'integer',
            'last_failed_at' => 'datetime',
            'canceled_at' => 'datetime',
        ];
    }
}
