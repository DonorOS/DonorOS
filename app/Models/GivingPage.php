<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Archivable;
use Database\Factories\GivingPageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A public page where a donor chooses a gift and is sent to the gateway to
 * pay. The gift is recorded when the gateway reports the payment.
 *
 * @property int $id
 * @property string $title
 * @property string $slug
 * @property string|null $intro
 * @property int|null $fund_id
 * @property int|null $campaign_id
 * @property list<int> $preset_amounts
 * @property bool $allow_recurring
 * @property bool $allow_fee_coverage
 * @property bool $is_published
 * @property bool $is_default
 * @property Carbon|null $archived_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Fund|null $fund
 * @property-read Campaign|null $campaign
 */
#[Fillable([
    'title',
    'slug',
    'intro',
    'fund_id',
    'campaign_id',
    'preset_amounts',
    'allow_recurring',
    'allow_fee_coverage',
    'is_published',
    'is_default',
])]
class GivingPage extends Model
{
    use Archivable;

    /** @use HasFactory<GivingPageFactory> */
    use HasFactory;

    /**
     * The amounts offered when a page names none, in cents.
     *
     * @var list<int>
     */
    public const array STANDARD_AMOUNTS = [2_500, 5_000, 10_000, 25_000, 50_000];

    /** @var array<string, mixed> */
    protected $attributes = [
        'preset_amounts' => '[2500,5000,10000,25000,50000]',
        'allow_recurring' => true,
        'allow_fee_coverage' => true,
        'is_published' => false,
        'is_default' => false,
    ];

    /**
     * The fund every gift on this page goes to. Null lets the donor choose
     * among the funds offered to the public.
     *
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
     * Pages the public can open: published and not archived.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->active()->where($this->qualifyColumn('is_published'), true);
    }

    public function isOpen(): bool
    {
        return $this->is_published && ! $this->isArchived();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'preset_amounts' => 'array',
            'allow_recurring' => 'boolean',
            'allow_fee_coverage' => 'boolean',
            'is_published' => 'boolean',
            'is_default' => 'boolean',
            'archived_at' => 'datetime',
        ];
    }
}
