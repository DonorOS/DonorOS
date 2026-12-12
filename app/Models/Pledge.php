<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\DateOnly;
use App\Enums\PledgeFrequency;
use App\Enums\PledgeStatus;
use Carbon\CarbonImmutable;
use Database\Factories\PledgeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A commitment to give a total. Received and remaining amounts are computed
 * from the posted gifts that name the pledge, never stored.
 *
 * @property int $id
 * @property int $constituent_id
 * @property int|null $fund_id
 * @property int|null $campaign_id
 * @property int $total_cents
 * @property string $currency
 * @property PledgeFrequency $frequency
 * @property int|null $installment_cents
 * @property CarbonImmutable $pledged_on
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property PledgeStatus $status
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Constituent $constituent
 * @property-read Fund|null $fund
 * @property-read Campaign|null $campaign
 * @property-read Collection<int, Gift> $gifts
 * @property-read Collection<int, RecurringPlan> $recurringPlans
 */
#[Fillable([
    'constituent_id',
    'fund_id',
    'campaign_id',
    'total_cents',
    'currency',
    'frequency',
    'installment_cents',
    'pledged_on',
    'starts_on',
    'ends_on',
    'status',
    'created_by',
])]
class Pledge extends Model
{
    /** @use HasFactory<PledgeFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = [
        'currency' => 'USD',
        'status' => 'active',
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
     * @return HasMany<Gift, $this>
     */
    public function gifts(): HasMany
    {
        return $this->hasMany(Gift::class);
    }

    /**
     * @return HasMany<RecurringPlan, $this>
     */
    public function recurringPlans(): HasMany
    {
        return $this->hasMany(RecurringPlan::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'total_cents' => 'integer',
            'frequency' => PledgeFrequency::class,
            'installment_cents' => 'integer',
            'pledged_on' => DateOnly::class,
            'starts_on' => DateOnly::class,
            'ends_on' => DateOnly::class,
            'status' => PledgeStatus::class,
        ];
    }
}
